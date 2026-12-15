@extends('layouts.app')

@section('title', 'Schedule')

@php
    $myTeamId = $myTeam?->id;
    $isMine = fn ($game) => $myTeamId && in_array($myTeamId, [$game->home_team_id, $game->away_team_id], true);
    $myGames = $games->filter($isMine)->values();
    $otherGames = $games->reject($isMine)->values();
    // Only sections with something in them; "My games" stays (with a one-liner) when the team has none yet.
    $gameSections = $games->isEmpty() ? [] : array_filter(
        $myTeam ? ['My games' => $myGames, 'Other games' => $otherGames] : ['Games' => $otherGames],
        fn ($list, $heading) => $heading === 'My games' || $list->isNotEmpty(),
        ARRAY_FILTER_USE_BOTH
    );
    $readOnly = $activeTournament && \App\Support\PlayerTournaments::isReadOnly($activeTournament);
@endphp

@section('content')
    <div class="page-body player-home">
        <div class="container">
            @include('partials.flash')

            <div class="player-home-head">
                <h1 class="player-home-title">Schedule</h1>
                @if ($tournaments->count() > 1)
                    @include('player._tournament-switcher', ['redirect' => 'schedule'])
                @elseif ($activeTournament)
                    <p class="card-subtitle mb-0">{{ $activeTournament->name }}</p>
                @endif
            </div>

            @if ($readOnly)
                <div class="note player-notice" data-player-notice>
                    <i class="fa-solid fa-lock" aria-hidden="true"></i>
                    {{ $activeTournament->name }} is {{ $activeTournament->status }} — shown read-only for your history.
                </div>
            @endif

            @if (! $activeTournament)
                <p class="player-empty-line" data-player-empty>No tournaments right now. Check back when the next tournament is announced.</p>
            @else
                @if ($games->isEmpty())
                    <p class="player-empty-line" data-no-games>No games scheduled yet.</p>
                @endif

                @foreach ($gameSections as $heading => $list)
                    <section class="page-section player-section" @if ($heading === 'My games') data-my-games @endif>
                        <h2 class="player-section-title">{{ $heading }}</h2>

                        @if ($list->isEmpty())
                            <p class="player-empty-line">No games for {{ $myTeam->name }} yet.</p>
                        @else
                            {{-- Phones: stacked cards --}}
                            <div class="player-game-cards only-mobile">
                                @foreach ($list as $game)
                                    <article class="card player-game-card" @if ($isMine($game)) data-my-game @endif>
                                        <div class="player-game-top">
                                            <span class="card-subtitle">{{ $game->scheduled_at->format('D, M d · h:i A') }}</span>
                                            <x-status-badge :status="$game->status" />
                                        </div>
                                        <div class="player-game-teams">
                                            <span class="team-name">{{ $game->homeTeam->name }}</span>
                                            @if ($game->home_score !== null && $game->away_score !== null)
                                                <span class="score">{{ $game->home_score }} - {{ $game->away_score }}</span>
                                            @else
                                                <span class="muted">vs</span>
                                            @endif
                                            <span class="team-name">{{ $game->awayTeam->name }}</span>
                                        </div>
                                        <div class="player-game-venue">
                                            <span><i class="fa-solid fa-location-dot" aria-hidden="true"></i> {{ $game->venue ?: 'TBA' }}</span>
                                            @if ($directions = $game->directionsUrl())
                                                <a href="{{ $directions }}" class="card-link" target="_blank" rel="noopener noreferrer">Directions</a>
                                            @endif
                                        </div>
                                    </article>
                                @endforeach
                            </div>

                            {{-- Desktop: a table --}}
                            <div class="table-wrap only-desktop">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th>Date & Time</th>
                                            <th>Home Team</th>
                                            <th>Away Team</th>
                                            <th class="num">Score</th>
                                            <th>Venue</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($list as $game)
                                            <tr @if ($isMine($game)) style="background: var(--red-soft);" @endif>
                                                <td>{{ $game->scheduled_at->format('M d, Y h:i A') }}</td>
                                                <td class="team-name">{{ $game->homeTeam->name }}</td>
                                                <td class="team-name">{{ $game->awayTeam->name }}</td>
                                                <td class="num">
                                                    @if ($game->home_score !== null && $game->away_score !== null)
                                                        <span class="score">{{ $game->home_score }} - {{ $game->away_score }}</span>
                                                    @else
                                                        <span class="muted">Not played</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    {{ $game->venue ?: 'TBA' }}
                                                    @if ($directions = $game->directionsUrl())
                                                        <br>
                                                        <a href="{{ $directions }}" class="card-link" target="_blank" rel="noopener noreferrer">
                                                            <i class="fa-solid fa-diamond-turn-right" aria-hidden="true"></i>
                                                            Directions
                                                        </a>
                                                    @endif
                                                </td>
                                                <td><x-status-badge :status="$game->status" /></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </section>
                @endforeach

                @if (! empty($standings))
                    <section class="page-section player-section" data-standings>
                        <h2 class="player-section-title">Standings</h2>
                        <div class="table-wrap">
                            <table class="table player-standings">
                                <thead>
                                    <tr>
                                        <th class="num">#</th>
                                        <th>Team</th>
                                        <th class="num">W-L</th>
                                        <th class="num">Pts</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($standings as $index => $standing)
                                        <tr @if ($myTeamId === $standing['team']->id) data-my-standing style="background: var(--red-soft);" @endif>
                                            <td class="num"><span class="rank">{{ $index + 1 }}</span></td>
                                            <td class="team-name">{{ $standing['team']->name }}</td>
                                            <td class="num">{{ $standing['wins'] }}-{{ $standing['losses'] }}</td>
                                            <td class="num"><span class="points">{{ $standing['points'] }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="field-hint">Completed games only: 2 points for a win, 1 for a loss.</p>
                    </section>
                @endif
            @endif
        </div>
    </div>
@endsection
