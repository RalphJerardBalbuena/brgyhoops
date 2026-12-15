@extends('layouts.app')

@section('title', 'Home')

@php
    use App\Support\RosterRules;

    $statusOf = fn ($team) => $team->pivot->status;
    $pendingRequests = $myRequests->filter(fn ($team) => $statusOf($team) === 'pending');
    $adminRemoved = $myRequests->filter(fn ($team) => $statusOf($team) === RosterRules::ADMIN_REJECTED);
    $pastRequests = $myRequests->filter(fn ($team) => in_array($statusOf($team), ['rejected', RosterRules::ADMIN_REJECTED], true));

    // One-line notices the player must not miss, shown above everything else.
    $notices = [];
    if ($activeTournament && $readOnly) {
        $notices[] = ['fa-lock', $activeTournament->name.' is '.$activeTournament->status.' — shown read-only for your history.'];
    }
    foreach ($pendingRequests as $requested) {
        $notices[] = ['fa-hourglass-half', 'Your request to join '.$requested->name.' is waiting for the manager.'];
    }
    if ($myTeam && $myTeam->application_status === 'rejected') {
        $notices[] = ['fa-circle-exclamation', $myTeam->name.'\'s registration was rejected. Your team manager can fix it and resubmit.'];
    }
    if ($myTeam && RosterRules::replacementWindowOpen($myTeam) && ($deadline = RosterRules::localDeadline($myTeam))) {
        $notices[] = ['fa-clock', $myTeam->name.' must replace players by '.$deadline->format('M d, h:i A').' (PHT).'];
    }

    $opponent = $nextGame && $myTeam
        ? ((int) $nextGame->home_team_id === (int) $myTeam->id ? $nextGame->awayTeam : $nextGame->homeTeam)
        : null;
    $formatDate = fn ($date) => $date ? \Illuminate\Support\Carbon::parse($date)->format('M d, Y') : null;
    $tournamentDirections = $activeTournament?->venueDirectionsUrl();
    $canJoin = $activeTournament && ! $myTeam && ! $readOnly;
@endphp

@section('content')
    <div class="page-body player-home">
        <div class="container">
            @include('partials.flash')

            <div class="player-home-head">
                <h1 class="player-home-title">Home</h1>
                @if ($tournaments->count() > 1)
                    @include('player._tournament-switcher')
                @endif
            </div>

            @foreach ($notices as [$icon, $text])
                <div class="note player-notice" data-player-notice>
                    <i class="fa-solid {{ $icon }}" aria-hidden="true"></i> {{ $text }}
                </div>
            @endforeach

            @if (! $activeTournament)
                {{-- No tournament at all: one friendly message --}}
                <div class="card player-empty" data-player-empty>
                    <h2 class="card-title">No tournaments are open right now.</h2>
                    <p class="card-text mb-0">Check back when the next tournament is announced.</p>
                </div>
            @elseif ($myTeam)
                {{-- 1. What's next: the team's next game --}}
                <section class="card card-current player-next-game" data-next-game-card>
                    <div class="section-kicker">Next game</div>
                    @if ($nextGame)
                        <h2 class="card-title">vs {{ $opponent?->name ?? 'TBA' }}</h2>
                        <p class="player-next-when">
                            <i class="fa-solid fa-calendar-days" aria-hidden="true"></i>
                            {{ $nextGame->scheduled_at->format('D, M d') }} · {{ $nextGame->scheduled_at->format('h:i A') }}
                        </p>
                        <p class="card-text">
                            <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
                            {{ $nextGame->venue ?: (\App\Support\Barangays::display($activeTournament->venue) ?? 'Venue to be announced') }}
                        </p>
                        @if ($directions = $nextGame->directionsUrl())
                            <a href="{{ $directions }}" class="button button-primary button-block" target="_blank" rel="noopener noreferrer" data-next-game-directions>
                                <i class="fa-solid fa-diamond-turn-right" aria-hidden="true"></i>
                                Get Directions
                            </a>
                        @endif
                    @else
                        <h2 class="card-title">No games scheduled yet</h2>
                        @if ($activeTournament->start_date)
                            <p class="card-text mb-0">{{ $activeTournament->name }} runs {{ $formatDate($activeTournament->start_date) }}@if ($activeTournament->end_date) – {{ $formatDate($activeTournament->end_date) }}@endif.</p>
                        @endif
                    @endif
                </section>

                {{-- 2 + 3. My tournament and my team, in one card --}}
                <section class="card player-summary" data-my-team>
                    <div class="player-summary-row">
                        <div>
                            <div class="detail-label">Tournament</div>
                            <div class="detail-value">{{ $activeTournament->name }}</div>
                            <div class="card-subtitle">
                                {{ ['ongoing' => 'Playing now', 'upcoming' => 'Coming up'][$activeTournament->status] ?? ucfirst((string) $activeTournament->status) }}
                                @if ($activeTournament->start_date) · {{ $formatDate($activeTournament->start_date) }}@if ($activeTournament->end_date) – {{ $formatDate($activeTournament->end_date) }}@endif @endif
                            </div>
                        </div>
                        @if ($tournamentDirections && ! $readOnly)
                            <a href="{{ $tournamentDirections }}" class="button button-light button-sm" target="_blank" rel="noopener noreferrer" data-venue-directions>
                                <i class="fa-solid fa-diamond-turn-right" aria-hidden="true"></i> Venue
                            </a>
                        @endif
                    </div>

                    <div class="player-summary-row">
                        <div>
                            <div class="detail-label">My team</div>
                            <div class="detail-value">{{ $myTeam->name }}</div>
                            <div class="card-subtitle">{{ $myTeam->roster->count() }} {{ $myTeam->roster->count() === 1 ? 'player' : 'players' }} · Manager: {{ $myTeam->manager->name ?? 'Not assigned' }}</div>
                        </div>
                        <x-status-badge :status="$myTeam->application_status ?? 'draft'" />
                    </div>

                    <details class="player-details">
                        <summary>View roster</summary>
                        <ul class="roster-list">
                            @foreach ($myTeam->roster as $teammate)
                                <li>
                                    <span class="avatar avatar-sm">{{ \Illuminate\Support\Str::substr($teammate->name ?? 'P', 0, 1) }}</span>
                                    {{ $teammate->name }}
                                    @if ($teammate->id === auth()->id())
                                        <span class="badge badge-dark badge-plain">You</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </details>

                    <div class="player-links">
                        <a href="{{ route('player.schedule') }}" class="card-link">Full schedule</a>
                        <a href="{{ route('public.tournament', $activeTournament) }}" class="card-link">View all teams</a>
                    </div>
                </section>
            @else
                {{-- No team: one friendly card with the single next step --}}
                <section class="card player-empty" data-player-empty>
                    <h2 class="card-title">You're not on a team yet</h2>
                    @if ($readOnly)
                        <p class="card-text mb-0">You did not play in {{ $activeTournament->name }}.</p>
                    @elseif ($teams->isNotEmpty())
                        <p class="card-text">Ask to join a team in {{ $activeTournament->name }}.</p>
                        <a href="#find-team" class="button button-primary button-block">
                            <i class="fa-solid fa-user-plus" aria-hidden="true"></i> Find a team to join
                        </a>
                    @else
                        <p class="card-text mb-0">No teams in {{ $activeTournament->name }} are taking players yet. Check back soon.</p>
                    @endif
                </section>
            @endif

            {{-- 4. Join requests: only when there are any --}}
            @if ($activeTournament && $myRequests->filter(fn ($team) => $statusOf($team) !== 'approved')->isNotEmpty())
                <section class="page-section player-section" data-join-requests>
                    <h2 class="player-section-title">My join requests</h2>
                    <div class="card card-flush">
                        <div class="list">
                            @foreach ($pendingRequests as $requestedTeam)
                                <div class="list-row" @if ($loop->first) style="border-top: 0;" @endif>
                                    <div class="list-title">{{ $requestedTeam->name }}</div>
                                    <x-status-badge status="pending" />
                                </div>
                            @endforeach
                        </div>
                    </div>

                    @if ($pastRequests->isNotEmpty())
                        <details class="player-details" @if ($pendingRequests->isEmpty() && $adminRemoved->isNotEmpty()) open @endif>
                            <summary>Show history ({{ $pastRequests->count() }})</summary>
                            <div class="list">
                                @foreach ($pastRequests as $requestedTeam)
                                    <div class="list-row">
                                        <div>
                                            <div class="list-title">{{ $requestedTeam->name }}</div>
                                            <div class="list-caption">
                                                @if ($statusOf($requestedTeam) === RosterRules::ADMIN_REJECTED)
                                                    Removed by an administrator. You may join a different team.
                                                @elseif ($myTeam)
                                                    Not approved — you are already on {{ $myTeam->name }}.
                                                @else
                                                    Not approved. You can request again if the team is still accepting players.
                                                @endif
                                            </div>
                                        </div>
                                        @if ($statusOf($requestedTeam) === RosterRules::ADMIN_REJECTED)
                                            <span class="badge badge-rejected">Not eligible</span>
                                        @else
                                            <x-status-badge :status="$statusOf($requestedTeam)" />
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    @endif
                </section>
            @endif

            {{-- 5. Teams looking for players: only without a team, and only if there are any --}}
            @if ($canJoin && $teams->isNotEmpty())
                <section class="page-section player-section" id="find-team">
                    <h2 class="player-section-title">Teams looking for players</h2>

                    <div class="grid grid-3 player-team-grid">
                        @foreach ($teams as $team)
                            @php
                                $myRequest = $myRequests->get($team->id);
                                $requestStatus = $myRequest ? $myRequest->pivot->status : null;
                            @endphp

                            <article class="card player-team-card">
                                <div class="card-top">
                                    <h3 class="card-title mb-0">{{ $team->name }}</h3>
                                    @if ($requestStatus === 'pending')
                                        <span class="badge badge-pending">Pending</span>
                                    @elseif ($requestStatus === 'rejected')
                                        <span class="badge badge-rejected">Rejected</span>
                                    @elseif ($requestStatus === RosterRules::ADMIN_REJECTED)
                                        <span class="badge badge-rejected">Not eligible</span>
                                    @endif
                                </div>
                                <p class="card-text">
                                    {{ $team->approved_players_count }} {{ $team->approved_players_count === 1 ? 'player' : 'players' }} · Manager: {{ $team->manager->name ?? 'Not assigned' }}
                                </p>

                                @if ($requestStatus === 'pending')
                                    <p class="card-text mb-0">Waiting for the manager to review your request.</p>
                                @elseif ($requestStatus === RosterRules::ADMIN_REJECTED)
                                    <p class="card-text mb-0" data-not-eligible>Not eligible for this team.</p>
                                @elseif ($requestStatus === 'rejected')
                                    <p class="card-text">Your previous request was rejected.</p>
                                    <form method="POST" action="{{ route('player.teams.request', $team) }}" data-confirm="Send a new request to join {{ $team->name }}?" data-confirm-title="Request to join again?" data-confirm-action="Send request">
                                        @csrf
                                        <button type="submit" class="button button-dark button-block" data-loading-text="Sending…">
                                            <i class="fa-solid fa-rotate" aria-hidden="true"></i> Try Again
                                        </button>
                                    </form>
                                @elseif ($team->approved_players_count >= RosterRules::maxPlayers())
                                    <p class="card-text mb-0">Roster full — not accepting requests.</p>
                                @else
                                    <form method="POST" action="{{ route('player.teams.request', $team) }}" data-confirm="Send a request to join {{ $team->name }}? The team manager will review it." data-confirm-title="Request to join?" data-confirm-action="Send request">
                                        @csrf
                                        <button type="submit" class="button button-primary button-block" data-loading-text="Sending…">
                                            <i class="fa-solid fa-user-plus" aria-hidden="true"></i> Request to Join
                                        </button>
                                    </form>
                                @endif
                            </article>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>
    </div>
@endsection
