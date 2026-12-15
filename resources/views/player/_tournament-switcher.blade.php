{{--
    Compact player tournament selector. Pages include it only when the player
    has more than one tournament to pick from (the read-only note for finished
    tournaments is shown by the page itself).
    Expects: $tournaments, $activeTournament; optional $redirect ('schedule').
--}}
<form method="POST" action="{{ route('player.tournaments.select') }}" class="player-switcher" data-tournament-switcher>
    @csrf
    <input type="hidden" name="redirect" value="{{ $redirect ?? 'teams' }}">

    <label for="player-tournament" class="sr-only">Tournament</label>
    <select id="player-tournament" name="tournament_id">
        @foreach ($tournaments as $tournament)
            <option value="{{ $tournament->id }}" @selected($activeTournament?->id === $tournament->id)>
                {{ $tournament->name }} ({{ ucfirst($tournament->status) }})
            </option>
        @endforeach
    </select>

    <button type="submit" class="button button-dark button-sm" data-loading-text="Switching…">Switch</button>
</form>
