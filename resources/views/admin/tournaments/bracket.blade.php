@extends('layouts.app')

@section('title', 'Bracket — ' . $tournament->name)

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/brgyhoops-bracket.css') }}">
@endpush

@section('content')
    <x-page-header
        kicker="Tournament Administration"
        icon="fa-sitemap"
        title="Tournament"
        highlight="Bracket"
        :description="$tournament->name . ' · ' . ($tournament->tournamentFormatLabel() ?? 'No format selected')"
    >
        <a href="{{ route('admin.tournaments.index') }}" class="button button-outline">
            <i class="fa-solid fa-trophy" aria-hidden="true"></i>
            Tournaments
        </a>
        <a href="{{ route('public.bracket', $tournament) }}" class="button button-outline">
            <i class="fa-solid fa-display" aria-hidden="true"></i>
            Public view
        </a>
    </x-page-header>

    <div class="page-body">
        <div class="container">
            @include('partials.flash')

            <section class="page-section">
                <div class="card">
                    <h2 class="card-title">Eligible teams ({{ $eligibleTeams->count() }})</h2>
                    <p class="card-text">
                        Approved teams that have not been eliminated. Matchups are drawn at random on the server
                        and saved; refreshing this page never reshuffles them.
                    </p>

                    @if ($problems)
                        <div class="note" style="border-left-color: var(--amber);">{{ implode(' ', $problems) }}</div>
                    @endif

                    @if (!$bracket)
                        <form method="POST" action="{{ route('admin.tournaments.bracket.generate', $tournament) }}" class="inline-form"
                              data-confirm="Randomly draw the {{ $tournament->tournamentFormatLabel() }} bracket for {{ $eligibleTeams->count() }} teams? The draw is saved."
                              data-confirm-title="Generate bracket?"
                              data-confirm-action="Generate bracket">
                            @csrf
                            <button type="submit" class="button button-primary" data-loading-text="Drawing…" @disabled($problems !== [])>
                                <i class="fa-solid fa-shuffle" aria-hidden="true"></i>
                                Generate bracket
                            </button>
                        </form>
                    @elseif (!$started)
                        <form method="POST" action="{{ route('admin.tournaments.bracket.generate', $tournament) }}" class="inline-form"
                              data-confirm="This replaces the saved bracket with a new random draw. Scheduled games stay but are unlinked from the old fixtures. Continue?"
                              data-confirm-title="Regenerate the bracket?"
                              data-confirm-action="Regenerate"
                              data-confirm-variant="danger">
                            @csrf
                            <input type="hidden" name="confirm_regenerate" value="1">
                            <button type="submit" class="button button-danger button-sm" data-loading-text="Drawing…" @disabled($problems !== [])>
                                <i class="fa-solid fa-rotate" aria-hidden="true"></i>
                                Regenerate bracket
                            </button>
                        </form>
                    @else
                        <details class="note" style="border-left-color: var(--red);" data-override-regenerate>
                            <summary><strong>Games have started.</strong> Ordinary regeneration is disabled.</summary>
                            <p class="card-text">
                                Exceptional regeneration discards the current draw and all bracket progress. Played games and
                                standings are kept, but they will no longer be linked to fixtures. Only do this to correct a serious error.
                            </p>
                            <form method="POST" action="{{ route('admin.tournaments.bracket.generate', $tournament) }}" class="field"
                                  data-confirm="Discard the current bracket even though games have started? This cannot be undone."
                                  data-confirm-title="Override and regenerate?"
                                  data-confirm-action="Override and regenerate"
                                  data-confirm-variant="danger">
                                @csrf
                                <input type="hidden" name="confirm_regenerate" value="1">
                                <input type="hidden" name="override_started" value="1">
                                <label for="confirm_name">Type the tournament name (<strong>{{ $tournament->name }}</strong>) to confirm</label>
                                <input id="confirm_name" name="confirm_name" type="text" required autocomplete="off">
                                <button type="submit" class="button button-danger button-sm" data-loading-text="Drawing…">
                                    Override and regenerate
                                </button>
                            </form>
                        </details>
                    @endif
                </div>
            </section>

            <section class="page-section">
                <div class="note" data-bracket-guidance>
                    <strong><i class="fa-solid fa-circle-info" aria-hidden="true"></i> How brackets work</strong>
                    <ul style="margin: 8px 0 0 18px;">
                        <li>Generating a bracket creates the <strong>fixtures</strong> (who plays whom). It does not schedule games.</li>
                        <li>
                            To play a fixture, open this tournament's dashboard and use <strong>Schedule → Add Game</strong> with the
                            same two teams. The game links to its fixture automatically; when its final score is recorded,
                            the winner advances.
                        </li>
                        <li>Byes need no game: the team advances automatically.</li>
                        @if ($tournament->tournament_format === 'combination')
                            <li>
                                Combination format: knockout fixtures show their group placeholders (e.g. "Group A #1") until
                                <strong>every group game has a recorded result</strong>; the qualifiers are then filled in and those
                                fixtures can be scheduled.
                            </li>
                        @endif
                        @if ($tournament->finals_format === 'best_of_3')
                            <li>Best-of-3 finals: schedule up to three games between the finalists; the first team to win two takes the title.</li>
                        @endif
                    </ul>

                    @if ($tournament->isManageable())
                        <form action="{{ route('tournaments.select', $tournament) }}" method="POST" class="inline-form" style="margin-top: 10px;">
                            @csrf
                            <button type="submit" class="button button-light button-sm" data-loading-text="Opening…">
                                <i class="fa-solid fa-calendar-days" aria-hidden="true"></i>
                                Open tournament dashboard to schedule games
                            </button>
                        </form>
                    @endif
                </div>
            </section>

            @if ($bracket)
                <section class="page-section">
                    @include('brackets._board', ['bracket' => $bracket, 'reveal' => session('bracket_reveal', false)])
                </section>
            @endif
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/brgyhoops-bracket.js') }}" defer></script>
@endpush
