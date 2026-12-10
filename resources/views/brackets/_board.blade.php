{{--
    S4.9: a saved bracket, read-only. Shows only team names and fixtures.
    Expects: $bracket (matches with homeTeam, awayTeam, winner, games), $reveal (bool).
    The reveal animation (public/js/brgyhoops-bracket.js) only replays these
    saved matchups; it never changes them.
--}}
@php
    $matches = $bracket->matches;
    $teamNames = $matches->flatMap(fn ($m) => [$m->homeTeam?->name, $m->awayTeam?->name])->filter()->unique()->values();
    $sections = [];

    foreach ($matches as $match) {
        $key = match ($match->stage) {
            'group' => 'Group ' . \App\Support\Brackets::groupLetter((int) $match->group_number),
            'knockout' => $bracket->format === 'combination' ? 'Knockout Stage' : 'Bracket',
            default => 'Fixtures',
        };
        $sections[$key][(string) $match->stage === 'knockout' ? $match->label : 'Round ' . $match->round][] = $match;
    }
@endphp

<div class="bracket-board"
     data-bracket-board
     data-reveal="{{ ($reveal ?? false) ? '1' : '0' }}"
     data-team-names='@json($teamNames)'>

    <div class="bracket-toolbar">
        <span class="badge">{{ $bracket->formatLabel() }}</span>
        @if ($bracket->finals_format)
            <span class="badge">{{ \App\Models\Tournament::FINALS_FORMATS[$bracket->finals_format] ?? $bracket->finals_format }} finals</span>
        @endif
        <span class="muted">Generated {{ $bracket->generated_at?->format('M d, Y h:i A') }}</span>
        <button type="button" class="button button-light button-sm" data-bracket-replay>
            <i class="fa-solid fa-shuffle" aria-hidden="true"></i>
            Replay reveal
        </button>
    </div>

    @foreach ($sections as $sectionName => $rounds)
        <section class="bracket-section">
            <h3 class="bracket-section-title">{{ $sectionName }}</h3>

            <div class="bracket-rounds {{ str_contains($sectionName, 'Group') || $sectionName === 'Fixtures' ? 'bracket-rounds-list' : '' }}">
                @foreach ($rounds as $roundLabel => $roundMatches)
                    <div class="bracket-round">
                        <div class="bracket-round-title">{{ preg_replace('/ · Bye$/', '', $roundLabel) }}</div>

                        @foreach ($roundMatches as $match)
                            @php
                                $decided = $match->winner_team_id !== null;
                            @endphp
                            <article class="bracket-match {{ $match->is_bye ? 'is-bye' : '' }}" data-bracket-match>
                                <div class="bracket-match-label">
                                    @if ($match->is_bye)
                                        Bye
                                    @else
                                        Game {{ $match->game_number }}
                                    @endif
                                </div>

                                @foreach (['home', 'away'] as $slot)
                                    @php
                                        $teamId = $slot === 'home' ? $match->home_team_id : $match->away_team_id;
                                        $isWinner = $decided && $teamId !== null && (int) $teamId === (int) $match->winner_team_id;
                                    @endphp
                                    @continue($match->is_bye && $slot === 'away')
                                    <div class="bracket-slot {{ $isWinner ? 'is-winner' : '' }} {{ $teamId === null ? 'is-tbd' : '' }}"
                                         data-bracket-slot
                                         data-final="{{ $match->slotName($slot) }}">{{ $match->slotName($slot) }}</div>
                                @endforeach

                                @if ($match->is_bye)
                                    <div class="bracket-match-note">Advances without a game</div>
                                @else
                                    @foreach ($match->games as $game)
                                        @if ($game->status === 'completed' && $game->home_score !== null && $game->away_score !== null)
                                            <div class="bracket-match-note">{{ $game->homeTeam?->name ?? 'Home' }} {{ $game->home_score }} – {{ $game->away_score }} {{ $game->awayTeam?->name ?? 'Away' }}</div>
                                        @elseif ($game->status === 'scheduled')
                                            <div class="bracket-match-note">{{ $game->scheduled_at?->format('M d, h:i A') }}</div>
                                        @endif
                                    @endforeach
                                @endif
                            </article>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </section>
    @endforeach
</div>
