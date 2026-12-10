<?php

namespace App\Support;

use App\Models\Bracket;
use App\Models\BracketMatch;
use App\Models\Game;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Server-side bracket generation and progression (S4.9).
 *
 * Teams are shuffled here, once, and the result is saved. The page
 * animation only replays the saved matchups; it never decides them.
 *
 * Formats follow the tournament's Sprint 3 settings:
 * - single_round_robin: every eligible team plays every other once
 *   (circle method; with an odd count one team has a bye each round).
 * - single_elimination: shuffled teams in a power-of-two bracket; byes
 *   fill the missing slots and advance automatically.
 * - combination: teams shuffled into groups, group round robins, then the
 *   top qualifiers_per_group of each group enter a knockout bracket.
 * A best-of-3 finals format makes the final a series (first to two wins).
 *
 * Byes are bracket rows only, never games, so standings are unaffected.
 * Games link to fixtures through games.bracket_match_id; sync() derives
 * winners from completed games and advances them.
 */
class Brackets
{
    public const ALREADY_GENERATED = 'A bracket has already been generated for this tournament.';

    /**
     * Approved teams that have not been eliminated.
     *
     * @return Collection<int, Team>
     */
    public static function eligibleTeams(Tournament $tournament): Collection
    {
        // Teams flagged for roster review after player rejections are left
        // out until the admin resolves them (finding #4).
        return $tournament->teams()
            ->where('application_status', 'approved')
            ->whereNull('eliminated_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Team $team) => RosterRules::reviewProblems($team) === [])
            ->values();
    }

    /**
     * Reasons a bracket cannot be generated from these teams.
     *
     * @return array<int, string>
     */
    public static function generationProblems(Tournament $tournament, Collection $teams): array
    {
        $format = $tournament->tournament_format;

        if (!array_key_exists((string) $format, Tournament::TOURNAMENT_FORMATS)) {
            return ['Choose a tournament format for this tournament before generating a bracket.'];
        }

        if ($tournament->status === 'completed') {
            return ['This tournament has already ended, so its bracket can no longer be generated.'];
        }

        if ($teams->count() < 2) {
            return ['At least two approved teams are needed to generate a bracket (currently ' . $teams->count() . ').'];
        }

        if ($format === 'combination') {
            $groups = (int) $tournament->group_count;
            $qualifiers = (int) $tournament->qualifiers_per_group;

            if ($groups < 2 || $qualifiers < 1) {
                return ['Set the number of groups (at least 2) and qualifiers per group for the combination format.'];
            }

            $smallestGroup = intdiv($teams->count(), $groups);

            if ($smallestGroup < 2) {
                return ["{$groups} groups need at least " . ($groups * 2) . ' approved teams (currently ' . $teams->count() . ').'];
            }

            if ($qualifiers >= $smallestGroup) {
                return ["With {$teams->count()} teams in {$groups} groups, the smallest group has {$smallestGroup} teams, so fewer than {$smallestGroup} can qualify from each group."];
            }
        }

        return [];
    }

    /**
     * Whether any game linked to the bracket has started (has a score or is completed).
     */
    public static function hasStarted(Bracket $bracket): bool
    {
        return Game::query()
            ->whereIn('bracket_match_id', $bracket->matches()->select('bracket_matches.id'))
            ->where(fn ($query) => $query->where('status', 'completed')
                ->orWhereNotNull('home_score')
                ->orWhereNotNull('away_score'))
            ->exists();
    }

    /**
     * Generate and save the tournament's bracket. Returns the problems, empty on success.
     *
     * $regenerate must be explicit to replace an existing bracket, and
     * $override additionally to replace one whose games have started
     * (those games are kept, only unlinked from the old fixtures).
     *
     * @return array<int, string>
     */
    public static function generate(Tournament $tournament, User $admin, bool $regenerate = false, bool $override = false): array
    {
        try {
            return DB::transaction(function () use ($tournament, $admin, $regenerate, $override) {
                $tournament = Tournament::whereKey($tournament->id)->lockForUpdate()->first();
                $existing = Bracket::where('tournament_id', $tournament->id)->lockForUpdate()->first();

                if ($existing && !$regenerate) {
                    return [self::ALREADY_GENERATED . ' Confirm regeneration to replace it.'];
                }

                if ($existing && self::hasStarted($existing) && !$override) {
                    return ['Games in this bracket have already started, so it cannot be regenerated normally.'];
                }

                $teams = self::eligibleTeams($tournament);

                if ($problems = self::generationProblems($tournament, $teams)) {
                    return $problems;
                }

                if ($existing) {
                    self::deleteBracket($existing);
                }

                $bracket = new Bracket();
                $bracket->forceFill([
                    'tournament_id' => $tournament->id,
                    'format' => $tournament->tournament_format,
                    'finals_format' => $tournament->finals_format,
                    'group_count' => $tournament->tournament_format === 'combination' ? $tournament->group_count : null,
                    'qualifiers_per_group' => $tournament->tournament_format === 'combination' ? $tournament->qualifiers_per_group : null,
                    'generated_by' => $admin->id,
                    'generated_at' => now(),
                    // Every game that exists now predates this draw. Read
                    // after the old bracket's games were unlinked.
                    'pre_draw_max_game_id' => (int) Game::max('id'),
                ])->save();

                $ids = Arr::shuffle($teams->modelKeys());
                $gameNumber = 1;

                match ($bracket->format) {
                    'single_round_robin' => self::buildRoundRobin($bracket, $ids, 'round_robin', null, $gameNumber),
                    'single_elimination' => self::buildKnockout(
                        $bracket,
                        array_map(fn ($id) => ['team' => $id, 'placeholder' => null], $ids),
                        $gameNumber
                    ),
                    'combination' => self::buildCombination($bracket, $ids, $gameNumber),
                };

                self::sync($bracket);

                return [];
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request generated it first; the unique index kept one.
            return [self::ALREADY_GENERATED];
        }
    }

    /**
     * Delete a bracket without relying on cascades through the
     * self-referencing next_match_id key (InnoDB limits such cascades).
     * Games are kept; only their fixture link is cleared.
     */
    private static function deleteBracket(Bracket $bracket): void
    {
        $matchIds = BracketMatch::where('bracket_id', $bracket->id)->pluck('id');

        Game::whereIn('bracket_match_id', $matchIds)->update(['bracket_match_id' => null]);
        BracketMatch::whereKey($matchIds)->update(['next_match_id' => null]);
        BracketMatch::whereKey($matchIds)->delete();

        $bracket->delete();
    }

    /**
     * Round robin fixtures by the circle method, in random order.
     *
     * @param  array<int, int>  $ids  team ids, already shuffled
     */
    private static function buildRoundRobin(Bracket $bracket, array $ids, string $stage, ?int $group, int &$gameNumber): void
    {
        if (count($ids) % 2 === 1) {
            $ids[] = null;
        }

        $count = count($ids);

        for ($round = 1; $round < $count; $round++) {
            $pairs = [];

            for ($i = 0; $i < $count / 2; $i++) {
                $a = $ids[$i];
                $b = $ids[$count - 1 - $i];
                // Alternate home/away so no team is always home.
                $pairs[] = ($round + $i) % 2 === 0 ? [$a, $b] : [$b, $a];
            }

            foreach (Arr::shuffle($pairs) as $index => [$home, $away]) {
                $bye = $home === null || $away === null;
                $prefix = $group !== null ? 'Group ' . self::groupLetter($group) . ' · ' : '';

                self::createMatch($bracket, [
                    'stage' => $stage,
                    'group_number' => $group,
                    'round' => $round,
                    'position' => $index + 1,
                    'game_number' => $bye ? null : $gameNumber++,
                    'label' => $prefix . 'Round ' . $round . ($bye ? ' · Bye' : ''),
                    'home_team_id' => $bye ? ($home ?? $away) : $home,
                    'away_team_id' => $bye ? null : $away,
                    'is_bye' => $bye,
                ]);
            }

            // Rotate every position except the first.
            $fixed = array_shift($ids);
            array_unshift($ids, array_pop($ids));
            array_unshift($ids, $fixed);
        }
    }

    /**
     * A knockout bracket from seeded slots (seed 1 first). Missing seeds up
     * to the next power of two are byes, spread by standard seeding so two
     * byes never meet.
     *
     * @param  array<int, array{team: int|null, placeholder: string|null}>  $slots
     */
    private static function buildKnockout(Bracket $bracket, array $slots, int &$gameNumber): void
    {
        $entrants = count($slots);
        $size = 1;

        while ($size < $entrants) {
            $size *= 2;
        }

        $rounds = (int) log($size, 2);
        $order = self::seedOrder($size);
        $created = [];

        for ($round = 1; $round <= $rounds; $round++) {
            $matchesInRound = intdiv($size, 2 ** $round);
            $label = self::knockoutRoundLabel($round, $rounds, $bracket->finals_format);

            for ($position = 1; $position <= $matchesInRound; $position++) {
                $attributes = [
                    'stage' => 'knockout',
                    'group_number' => null,
                    'round' => $round,
                    'position' => $position,
                    'label' => $label,
                    'is_bye' => false,
                ];

                if ($round === 1) {
                    $home = $slots[$order[($position - 1) * 2] - 1] ?? null;
                    $away = $slots[$order[($position - 1) * 2 + 1] - 1] ?? null;
                    $bye = $home === null || $away === null;
                    $only = $home ?? $away;

                    $attributes += [
                        'home_team_id' => $bye ? $only['team'] : $home['team'],
                        'home_placeholder' => $bye ? $only['placeholder'] : $home['placeholder'],
                        'away_team_id' => $bye ? null : $away['team'],
                        'away_placeholder' => $bye ? null : $away['placeholder'],
                    ];
                    $attributes['is_bye'] = $bye;

                    if ($bye) {
                        $attributes['label'] = $label . ' · Bye';
                    }
                }

                if (!$attributes['is_bye']) {
                    $attributes['game_number'] = $gameNumber++;
                }

                $created[$round][$position] = self::createMatch($bracket, $attributes);
            }
        }

        // Link each match to the one its winner advances to.
        for ($round = 1; $round < $rounds; $round++) {
            foreach ($created[$round] as $position => $match) {
                $match->forceFill([
                    'next_match_id' => $created[$round + 1][(int) ceil($position / 2)]->id,
                    'next_slot' => $position % 2 === 1 ? 'home' : 'away',
                ])->save();
            }
        }
    }

    /**
     * Combination: shuffled teams dealt into groups, group round robins,
     * then a knockout bracket of group qualifiers (filled in by sync()).
     *
     * @param  array<int, int>  $ids  team ids, already shuffled
     */
    private static function buildCombination(Bracket $bracket, array $ids, int &$gameNumber): void
    {
        $groups = (int) $bracket->group_count;
        $qualifiers = (int) $bracket->qualifiers_per_group;
        $members = array_fill(1, $groups, []);

        foreach ($ids as $index => $id) {
            $members[($index % $groups) + 1][] = $id;
        }

        foreach ($members as $group => $groupIds) {
            self::buildRoundRobin($bracket, $groupIds, 'group', $group, $gameNumber);
        }

        // Seeds: every group winner first, then every runner-up, etc., so
        // group winners meet lower-placed qualifiers from other groups.
        $slots = [];

        for ($rank = 1; $rank <= $qualifiers; $rank++) {
            for ($group = 1; $group <= $groups; $group++) {
                $slots[] = ['team' => null, 'placeholder' => 'Group ' . self::groupLetter($group) . ' #' . $rank];
            }
        }

        self::buildKnockout($bracket, $slots, $gameNumber);
    }

    /**
     * Standard bracket seed order for a power-of-two size, e.g. 8 → 1,8,4,5,2,7,3,6.
     *
     * @return array<int, int>
     */
    private static function seedOrder(int $size): array
    {
        $order = [1];

        for ($count = 2; $count <= $size; $count *= 2) {
            $next = [];

            foreach ($order as $seed) {
                $next[] = $seed;
                $next[] = $count + 1 - $seed;
            }

            $order = $next;
        }

        return $order;
    }

    public static function knockoutRoundLabel(int $round, int $rounds, ?string $finalsFormat): string
    {
        return match ($rounds - $round) {
            0 => 'Finals' . ($finalsFormat === 'best_of_3' ? ' (Best-of-3)' : ''),
            1 => 'Semifinals',
            2 => 'Quarterfinals',
            default => 'Round ' . $round,
        };
    }

    public static function groupLetter(int $group): string
    {
        return chr(ord('A') + $group - 1);
    }

    private static function createMatch(Bracket $bracket, array $attributes): BracketMatch
    {
        $match = new BracketMatch();
        $match->forceFill($attributes + ['bracket_id' => $bracket->id])->save();

        return $match;
    }

    /*
    |--------------------------------------------------------------------------
    | Progression
    |--------------------------------------------------------------------------
    */

    /**
     * Link a saved game to its open fixture (same two teams, not a bye),
     * then recompute the bracket. Called from Game model events.
     */
    public static function gameSaved(Game $game): void
    {
        if (!Bracket::supported()) {
            return;
        }

        $bracket = Bracket::where('tournament_id', $game->tournament_id)->first();

        if (!$bracket) {
            return;
        }

        // A linked game whose teams were edited no longer belongs to its fixture.
        if ($game->bracket_match_id !== null) {
            $fixture = BracketMatch::find($game->bracket_match_id);

            if (!$fixture || !self::sameTeams($fixture, $game)) {
                $game->forceFill(['bracket_match_id' => null])->saveQuietly();
            }
        }

        // Clears stale links, links this game if its fixture is open, and
        // recomputes winners.
        self::sync($bracket);
    }

    /**
     * Link the game to the open fixture for its two teams, if any.
     */
    private static function link(Bracket $bracket, Game $game): bool
    {
        // Games from before this draw (e.g. kept through an override
        // regeneration) are never pulled into the new bracket.
        if ($bracket->pre_draw_max_game_id !== null && (int) $game->id <= (int) $bracket->pre_draw_max_game_id) {
            return false;
        }

        $match = self::openFixtureFor($bracket, (int) $game->home_team_id, (int) $game->away_team_id);

        if (!$match) {
            return false;
        }

        $game->forceFill(['bracket_match_id' => $match->id])->saveQuietly();

        return true;
    }

    /**
     * Whether the game is between exactly the fixture's two teams.
     */
    private static function sameTeams(BracketMatch $match, Game $game): bool
    {
        $fixture = [(int) $match->home_team_id, (int) $match->away_team_id];
        $teams = [(int) $game->home_team_id, (int) $game->away_team_id];
        sort($fixture);
        sort($teams);

        return $match->home_team_id !== null && $match->away_team_id !== null && $fixture === $teams;
    }

    /**
     * Unlink games that no longer match their fixture's teams (e.g. a
     * different team advanced after an earlier result was corrected), so
     * they neither block the slot nor decide it.
     */
    private static function unlinkStaleGames(BracketMatch $match): void
    {
        $stale = $match->games->reject(fn (Game $game) => self::sameTeams($match, $game));

        if ($stale->isNotEmpty()) {
            Game::whereKey($stale->modelKeys())->update(['bracket_match_id' => null]);
            $match->setRelation('games', $match->games->diff($stale)->values());
        }
    }

    public static function gameDeleted(Game $game): void
    {
        if (!Bracket::supported()) {
            return;
        }

        if ($bracket = Bracket::where('tournament_id', $game->tournament_id)->first()) {
            self::sync($bracket);
        }
    }

    /**
     * The earliest undecided fixture between the two teams. A best-of-3
     * final accepts up to three games; every other fixture takes one.
     */
    private static function openFixtureFor(Bracket $bracket, int $homeId, int $awayId): ?BracketMatch
    {
        return $bracket->matches()
            ->withCount('games')
            ->where('is_bye', false)
            ->whereNull('winner_team_id')
            ->where(fn ($query) => $query
                ->where(fn ($pair) => $pair->where('home_team_id', $homeId)->where('away_team_id', $awayId))
                ->orWhere(fn ($pair) => $pair->where('home_team_id', $awayId)->where('away_team_id', $homeId)))
            ->get()
            ->first(fn (BracketMatch $match) => $match->games_count < (self::isSeriesFinal($bracket, $match) ? 3 : 1));
    }

    private static function isSeriesFinal(Bracket $bracket, BracketMatch $match): bool
    {
        return $bracket->finals_format === 'best_of_3'
            && $match->stage === 'knockout'
            && $match->next_match_id === null;
    }

    /**
     * Recompute every winner and knockout slot from completed games. Only
     * changed rows are written, so this is safe to run after any change.
     */
    public static function sync(Bracket $bracket): void
    {
        // Recompute, then give unlinked games a chance to link to fixtures
        // whose teams now match them (e.g. a correction was reverted).
        // Bounded: each pass can only add links.
        for ($pass = 0; $pass < 5; $pass++) {
            self::recompute($bracket);

            $loose = Game::where('tournament_id', $bracket->tournament_id)
                ->whereNull('bracket_match_id')
                ->where('status', '!=', 'cancelled')
                ->orderBy('scheduled_at')
                ->orderBy('id')
                ->get();

            $linked = false;

            foreach ($loose as $game) {
                $linked = self::link($bracket, $game) || $linked;
            }

            if (!$linked) {
                return;
            }
        }
    }

    private static function recompute(Bracket $bracket): void
    {
        $matches = $bracket->matches()->with('games')->get();
        $winners = [];

        // Round robin and group fixtures.
        foreach ($matches->where('stage', '!=', 'knockout') as $match) {
            if (!$match->is_bye) {
                self::unlinkStaleGames($match);
            }

            self::saveIfChanged($match, [
                'winner_team_id' => $match->is_bye ? $match->home_team_id : self::decide($bracket, $match),
            ]);
        }

        // Combination: fill knockout slots once every group game is decided.
        $rankings = $bracket->format === 'combination' ? self::groupRankings($matches) : [];

        $knockout = $matches->where('stage', 'knockout')->sortBy([['round', 'asc'], ['position', 'asc']]);

        foreach ($knockout as $match) {
            if ((int) $match->round === 1) {
                $home = $match->home_placeholder ? self::fromPlaceholder($match->home_placeholder, $rankings) : $match->home_team_id;
                $away = $match->away_placeholder ? self::fromPlaceholder($match->away_placeholder, $rankings) : $match->away_team_id;
            } else {
                $feeders = $knockout->where('next_match_id', $match->id);
                $home = $winners[$feeders->firstWhere('next_slot', 'home')?->id] ?? null;
                $away = $winners[$feeders->firstWhere('next_slot', 'away')?->id] ?? null;
            }

            $match->home_team_id = $home;
            $match->away_team_id = $away;

            if (!$match->is_bye) {
                self::unlinkStaleGames($match);
            }

            $winner = match (true) {
                $match->is_bye => $home ?? $away,
                $home !== null && $away !== null => self::decide($bracket, $match),
                default => null,
            };

            $winners[$match->id] = $winner;

            self::saveIfChanged($match, ['home_team_id' => $home, 'away_team_id' => $away, 'winner_team_id' => $winner]);
        }
    }

    /**
     * The fixture's winner from its completed, scored games between its own
     * two teams (first to two wins for a best-of-3 final), or null.
     */
    private static function decide(Bracket $bracket, BracketMatch $match): ?int
    {
        $pair = [(int) $match->home_team_id, (int) $match->away_team_id];
        $wins = [];

        foreach ($match->games as $game) {
            $teams = [(int) $game->home_team_id, (int) $game->away_team_id];

            if (
                $game->status !== 'completed'
                || $game->home_score === null
                || $game->away_score === null
                || (int) $game->home_score === (int) $game->away_score
                || array_diff($pair, $teams) !== []
            ) {
                continue;
            }

            $winner = $game->home_score > $game->away_score ? (int) $game->home_team_id : (int) $game->away_team_id;
            $wins[$winner] = ($wins[$winner] ?? 0) + 1;

            if ($wins[$winner] >= (self::isSeriesFinal($bracket, $match) ? 2 : 1)) {
                return $winner;
            }
        }

        return null;
    }

    /**
     * Final group rankings (team ids, best first) keyed by group number,
     * or [] until every group game has been decided. Ranked by wins, then
     * point difference in group games, then team id.
     *
     * @return array<int, array<int, int>>
     */
    private static function groupRankings(Collection $matches): array
    {
        $groupMatches = $matches->where('stage', 'group');
        $played = $groupMatches->where('is_bye', false);

        if ($played->isEmpty() || $played->contains(fn (BracketMatch $match) => $match->winner_team_id === null)) {
            return [];
        }

        $table = [];

        foreach ($groupMatches as $match) {
            foreach (array_filter([$match->home_team_id, $match->away_team_id]) as $teamId) {
                $table[$match->group_number][$teamId] ??= ['wins' => 0, 'diff' => 0];
            }

            if ($match->is_bye) {
                continue;
            }

            $table[$match->group_number][$match->winner_team_id]['wins']++;

            foreach ($match->games as $game) {
                if ($game->status === 'completed' && $game->home_score !== null && $game->away_score !== null) {
                    $diff = (int) $game->home_score - (int) $game->away_score;

                    if (isset($table[$match->group_number][$game->home_team_id])) {
                        $table[$match->group_number][$game->home_team_id]['diff'] += $diff;
                    }

                    if (isset($table[$match->group_number][$game->away_team_id])) {
                        $table[$match->group_number][$game->away_team_id]['diff'] -= $diff;
                    }
                }
            }
        }

        $rankings = [];

        foreach ($table as $group => $rows) {
            uksort($rows, fn ($a, $b) => [$rows[$b]['wins'], $rows[$b]['diff'], $a] <=> [$rows[$a]['wins'], $rows[$a]['diff'], $b]);
            $rankings[$group] = array_keys($rows);
        }

        return $rankings;
    }

    /**
     * @param  array<int, array<int, int>>  $rankings
     */
    private static function fromPlaceholder(string $placeholder, array $rankings): ?int
    {
        if (!preg_match('/^Group ([A-Z]) #(\d+)$/', $placeholder, $parts)) {
            return null;
        }

        $group = ord($parts[1]) - ord('A') + 1;

        return $rankings[$group][(int) $parts[2] - 1] ?? null;
    }

    private static function saveIfChanged(BracketMatch $match, array $attributes): void
    {
        $match->forceFill($attributes);

        if ($match->isDirty()) {
            $match->save();
        }
    }
}
