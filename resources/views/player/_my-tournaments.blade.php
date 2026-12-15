{{--
    Player: ongoing and upcoming tournaments their (approved) team is in, with
    the next game, venue, map (when the embed key is set) and directions.
    Expects: $myTournaments from PlayerTournaments::myTournaments().
--}}
<section class="page-section" id="my-tournaments" data-my-tournaments>
    <div class="section-heading">
        <div>
            <div class="section-kicker">My Tournaments</div>
            <h2>Where you're playing</h2>
            <p>Tournaments your team is in, with your next game and directions to the venue.</p>
        </div>
    </div>

    @forelse ($myTournaments as $entry)
        @php
            $tournament = $entry['tournament'];
            $team = $entry['team'];
            $game = $entry['nextGame'];
            $opponent = $game ? ((int) $game->home_team_id === (int) $team->id ? $game->awayTeam : $game->homeTeam) : null;
            $venueQuery = \App\Support\Barangays::mapQuery($tournament->venue);
        @endphp

        <div class="card my-tournament" data-my-tournament="{{ $tournament->id }}">
            <div class="card-top">
                <div>
                    <span class="badge badge-{{ $tournament->status === 'ongoing' ? 'approved' : 'pending' }}">
                        {{ $tournament->status === 'ongoing' ? 'Playing now' : 'Coming up' }}
                    </span>
                    <h3 class="card-title" style="margin-top: 8px;">{{ $tournament->name }}</h3>
                    <p class="card-text mb-0">
                        {{ $team->name }}
                        @if ($tournament->start_date)
                            · {{ \Illuminate\Support\Carbon::parse($tournament->start_date)->format('M d, Y') }}
                            @if ($tournament->end_date) – {{ \Illuminate\Support\Carbon::parse($tournament->end_date)->format('M d, Y') }} @endif
                        @endif
                    </p>
                </div>
            </div>

            <div class="details details-3">
                <div>
                    <div class="detail-label">Next game</div>
                    <div class="detail-value" data-next-game>
                        @if ($game)
                            vs {{ $opponent?->name ?? 'TBA' }}
                        @else
                            No games scheduled yet
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Date</div>
                    <div class="detail-value">{{ $game ? $game->scheduled_at->format('M d, Y') : '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Time</div>
                    <div class="detail-value">{{ $game ? $game->scheduled_at->format('h:i A') : '—' }}</div>
                </div>
            </div>

            @if ($game && ($gameDirections = $game->directionsUrl()) && $game->venue)
                <p class="card-text" style="margin-top: 10px;">
                    Game venue: {{ $game->venue }} ·
                    <a href="{{ $gameDirections }}" class="card-link" target="_blank" rel="noopener noreferrer" data-game-directions>
                        <i class="fa-solid fa-diamond-turn-right" aria-hidden="true"></i> Directions to game
                    </a>
                </p>
            @endif

            @if ($venueQuery)
                <x-venue-map :venue="$venueQuery" :latitude="$tournament->venue_lat" :longitude="$tournament->venue_lng" class="my-tournament-venue" />
            @else
                <p class="card-text muted" style="margin-top: 10px;">Venue to be announced.</p>
            @endif
        </div>
    @empty
        <div class="card" data-my-tournaments-empty>
            <p class="card-text mb-0">
                You're not in any tournament yet. Once your team is approved for an upcoming or ongoing
                tournament, it will appear here with your next game and directions.
            </p>
        </div>
    @endforelse
</section>