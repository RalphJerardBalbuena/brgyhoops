<?php

namespace App\Support;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Roster rules for the team application workflow.
 *
 * Roster membership is an `approved` row in player_team. Application status
 * lives on teams.application_status: draft → pending → approved | rejected,
 * and a rejected team can be corrected and resubmitted.
 */
class RosterRules
{
    /**
     * Application statuses in which the roster may still change.
     */
    public const EDITABLE_STATUSES = ['draft', 'rejected'];

    /**
     * player_team status for a player an admin rejected individually (S4.7).
     * Kept with its reason as history; never counts toward the roster and
     * cannot be re-requested for the same team.
     */
    public const ADMIN_REJECTED = 'admin_rejected';

    /**
     * Team statuses in which an admin reviews individual players.
     */
    public const PLAYER_REVIEW_STATUSES = ['pending', 'approved'];

    public static function minPlayers(): int
    {
        return max(1, (int) config('brgyhoops.roster.min_players', 5));
    }

    public static function maxPlayers(): int
    {
        return max(self::minPlayers(), (int) config('brgyhoops.roster.max_players', 12));
    }

    /**
     * Number of approved players on the team's roster.
     */
    public static function rosterCount(Team $team): int
    {
        return DB::table('player_team')
            ->where('team_id', $team->id)
            ->where('status', 'approved')
            ->count();
    }

    /**
     * Whether the roster can currently be changed (not under review or approved).
     */
    public static function rosterIsEditable(Team $team): bool
    {
        return in_array($team->application_status ?? 'draft', self::EDITABLE_STATUSES, true);
    }

    /**
     * Whether the team has players an admin rejected individually.
     */
    public static function hasAdminRejectedPlayers(Team $team): bool
    {
        return DB::table('player_team')
            ->where('team_id', $team->id)
            ->where('status', self::ADMIN_REJECTED)
            ->exists();
    }

    /**
     * Whether a submitted team may currently take replacement players (S4.8):
     * an admin rejected at least one player and the team's replacement
     * deadline has not passed. The usual size and age rules still apply.
     */
    public static function replacementWindowOpen(Team $team): bool
    {
        return in_array($team->application_status, self::PLAYER_REVIEW_STATUSES, true)
            && $team->replacement_deadline !== null
            && now()->lte($team->replacement_deadline)
            && self::hasAdminRejectedPlayers($team);
    }

    /**
     * Team statuses from which a team may be deleted.
     */
    public const DELETABLE_STATUSES = ['draft', 'rejected'];

    /**
     * Reasons the team may not be deleted (empty when it may).
     *
     * Deleting a team cascades to its games in the database, so a team is
     * deletable only while it has no tournament history at all: it must be
     * a draft or rejected team with no games, payment record, or bracket
     * fixture. Games, scores and results are never removed this way.
     *
     * @return array<int, string>
     */
    public static function deletionProblems(Team $team): array
    {
        $status = $team->application_status ?? 'draft';

        if (!in_array($status, self::DELETABLE_STATUSES, true)) {
            return [$status === 'approved'
                ? 'An approved team cannot be deleted; it is part of the tournament record.'
                : 'This team is awaiting admin review and cannot be deleted.'];
        }

        $problems = [];

        if (DB::table('games')->where('home_team_id', $team->id)->orWhere('away_team_id', $team->id)->exists()) {
            $problems[] = 'This team has games on the schedule or in the results, so it cannot be deleted.';
        }

        if (\App\Models\Tournament::supportsEntryFee() && DB::table('team_payments')->where('team_id', $team->id)->exists()) {
            $problems[] = 'This team has a payment record, so it cannot be deleted.';
        }

        if (
            \App\Models\Bracket::supported()
            && DB::table('bracket_matches')->where(fn ($query) => $query
                ->where('home_team_id', $team->id)
                ->orWhere('away_team_id', $team->id)
                ->orWhere('winner_team_id', $team->id))->exists()
        ) {
            $problems[] = 'This team is part of a tournament bracket, so it cannot be deleted.';
        }

        return $problems;
    }

    /**
     * Organizer-facing timezone for deadlines (Asia/Manila by default).
     */
    public static function localTimezone(): string
    {
        return (string) config('app.tournament_timezone', 'Asia/Manila');
    }

    /**
     * A deadline typed in local time (e.g. "2026-11-20T17:00"), as UTC
     * (the app timezone) for storage.
     */
    public static function deadlineFromLocal(string $value): \Carbon\CarbonInterface
    {
        return \Illuminate\Support\Carbon::parse($value, self::localTimezone())->setTimezone(config('app.timezone'));
    }

    /**
     * The team's deadline in local time for display and editing, or null.
     */
    public static function localDeadline(Team $team): ?\Carbon\CarbonInterface
    {
        return $team->replacement_deadline?->copy()->setTimezone(self::localTimezone());
    }

    /**
     * Replacement players the manager may still approve (S4.8): one per
     * player an admin rejected, minus players already approved as
     * replacements (player_team.is_replacement). Only meaningful inside the
     * replacement window.
     */
    public static function replacementSlotsRemaining(Team $team): int
    {
        $rejectedCount = DB::table('player_team')
            ->where('team_id', $team->id)
            ->where('status', self::ADMIN_REJECTED)
            ->count();

        // Replacements are marked explicitly when approved in the window.
        $replacements = DB::table('player_team')
            ->where('team_id', $team->id)
            ->where('status', 'approved')
            ->where('is_replacement', true)
            ->count();

        return max(0, $rejectedCount - $replacements);
    }

    /**
     * Why a submitted or approved team whose players were rejected by an admin
     * needs review right now (S4.7, finding #4): its roster is outside the
     * 5–12 limit or has an ineligible player. Empty when compliant. Such a
     * team is not auto-rejected, but cannot be newly scheduled or drawn into
     * a bracket until the roster is fixed or the admin decides.
     *
     * @return array<int, string>
     */
    public static function reviewProblems(Team $team): array
    {
        if (
            !in_array($team->application_status, self::PLAYER_REVIEW_STATUSES, true)
            || !self::hasAdminRejectedPlayers($team)
        ) {
            return [];
        }

        $count = self::rosterCount($team);
        $problems = [];

        if ($count < self::minPlayers() || $count > self::maxPlayers()) {
            $problems[] = 'After player rejections the roster has ' . $count . ' approved players (needs ' . self::minPlayers() . '–' . self::maxPlayers() . ').';
        }

        return array_merge($problems, self::ageProblems($team));
    }

    /**
     * Why the team needs an admin decision after its replacement deadline
     * passed (S4.8), empty when the roster is compliant or no deadline has
     * passed. The team is only flagged; nothing is rejected automatically.
     *
     * @return array<int, string>
     */
    public static function postDeadlineProblems(Team $team): array
    {
        if ($team->replacement_deadline === null || now()->lte($team->replacement_deadline)) {
            return [];
        }

        $count = self::rosterCount($team);
        $problems = [];

        if ($count < self::minPlayers() || $count > self::maxPlayers()) {
            $problems[] = 'The replacement deadline has passed with ' . $count . ' approved players (needs ' . self::minPlayers() . '–' . self::maxPlayers() . ').';
        }

        return array_merge($problems, self::ageProblems($team));
    }

    /**
     * Whether the player already has an approved spot on another team
     * in the same tournament.
     */
    public static function playerOnOtherTeamInTournament(User $player, Team $team): bool
    {
        return DB::table('player_team')
            ->join('teams', 'teams.id', '=', 'player_team.team_id')
            ->where('player_team.player_id', $player->id)
            ->where('player_team.status', 'approved')
            ->where('teams.tournament_id', $team->tournament_id)
            ->where('teams.id', '!=', $team->id)
            ->exists();
    }

    /**
     * Reason a player cannot be added to the team's roster, or null if allowed.
     */
    public static function joinBlocker(Team $team, User $player): ?string
    {
        if (!self::rosterIsEditable($team)) {
            if (!self::replacementWindowOpen($team)) {
                return $team->application_status === 'pending'
                    ? 'This team\'s roster is under admin review and cannot change right now.'
                    : 'This team\'s roster has been approved and is closed.';
            }

            // Replacement window: only as many players as the admin rejected.
            if (self::replacementSlotsRemaining($team) <= 0) {
                return 'This team has already filled every replacement slot for its rejected players.';
            }
        }

        if (self::rosterCount($team) >= self::maxPlayers()) {
            return 'This team\'s roster is full (' . self::maxPlayers() . ' players).';
        }

        if (self::playerOnOtherTeamInTournament($player, $team)) {
            return 'This player is already on another team in this tournament.';
        }

        if ($ageProblem = $team->tournament?->ageEligibilityProblem($player)) {
            return $ageProblem;
        }

        return null;
    }

    /**
     * Age-eligibility problems of the team's approved roster (S4.1), so a
     * roster cannot be submitted or approved with an ineligible player, e.g.
     * after the admin changes the tournament's age range or start date.
     *
     * @return array<int, string>
     */
    public static function ageProblems(Team $team): array
    {
        $tournament = $team->tournament;

        if (!$tournament || !$tournament->hasAgeLimit()) {
            return [];
        }

        return $team->roster()
            ->orderBy('name')
            ->get()
            ->map(fn (User $player) => $tournament->ageEligibilityProblem($player))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Problems preventing the team from being submitted (empty when eligible).
     *
     * @return array<int, string>
     */
    public static function submissionProblems(Team $team): array
    {
        $problems = [];

        if (!self::rosterIsEditable($team)) {
            $problems[] = $team->application_status === 'pending'
                ? 'This team has already been submitted and is awaiting admin review.'
                : 'This team has already been approved.';

            return $problems;
        }

        $count = self::rosterCount($team);

        if ($count < self::minPlayers()) {
            $problems[] = 'A team needs at least ' . self::minPlayers() . ' approved players (currently ' . $count . ').';
        }

        if ($count > self::maxPlayers()) {
            $problems[] = 'A team can have at most ' . self::maxPlayers() . ' approved players (currently ' . $count . ').';
        }

        return array_merge($problems, self::ageProblems($team));
    }

    /**
     * Roster-size problems an admin should see before approving (empty when valid).
     *
     * @return array<int, string>
     */
    public static function approvalProblems(Team $team): array
    {
        $count = self::rosterCount($team);
        $problems = [];

        if ($count < self::minPlayers() || $count > self::maxPlayers()) {
            $problems[] = 'The roster must have between ' . self::minPlayers() . ' and ' . self::maxPlayers() . ' approved players (currently ' . $count . ').';
        }

        return array_merge($problems, self::ageProblems($team));
    }
}
