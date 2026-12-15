@extends('layouts.app')

@section('title', $tournament->name)

@php
    $prizePool = $tournament->formattedPrizePool();
@endphp

@section('content')
    <x-page-header
        kicker="Open Tournament"
        icon="fa-door-open"
        :title="$tournament->name"
        :description="$tournament->typeLabel() . ' tournament. Review the details below before requesting to take part.'"
    >
        <x-slot:meta>
            <x-status-badge :status="$tournament->status" />

            @if ($isAssigned)
                <span class="badge badge-dark">Assigned</span>
            @endif

            @if ($application)
                <span class="badge badge-{{ $application->badgeClass() }}">{{ $application->status === 'conflict' ? 'Schedule conflict' : 'Application ' . $application->status }}</span>
            @endif
        </x-slot:meta>

        <a href="{{ route('manager.open-tournaments.index') }}" class="button button-outline">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
            Back to open tournaments
        </a>
    </x-page-header>

    <div class="page-body">
        <div class="container">
            @include('partials.flash')

            <section class="page-section">
                <div class="card card-ring">
                    <h2 class="card-title">Tournament details</h2>

                    <div class="details">
                        <div>
                            <div class="detail-label">Type</div>
                            <div class="detail-value">{{ $tournament->typeLabel() }}</div>
                        </div>

                        <div>
                            <div class="detail-label">Start Date</div>
                            <div class="detail-value">
                                {{ $tournament->start_date ? $tournament->start_date->format('M d, Y') : 'Not set' }}
                            </div>
                        </div>

                        <div>
                            <div class="detail-label">End Date</div>
                            <div class="detail-value">
                                {{ $tournament->end_date ? $tournament->end_date->format('M d, Y') : 'Not set' }}
                            </div>
                        </div>

                        <div>
                            <div class="detail-label">Prize Pool</div>
                            <div class="detail-value">{{ $prizePool ?? 'Not announced' }}</div>
                        </div>

                        <div>
                            <div class="detail-label">Tournament Format</div>
                            <div class="detail-value">{{ $tournament->tournamentFormatLabel() ?? 'Not specified' }}</div>
                        </div>

                        <div>
                            <div class="detail-label">Finals Format</div>
                            <div class="detail-value">{{ $tournament->finalsFormatLabel() ?? 'Not specified' }}</div>
                        </div>

                        @if (filled($tournament->venue))
                            <div>
                                <div class="detail-label">Venue</div>
                                <div class="detail-value">{{ \App\Support\Barangays::display($tournament->venue) }}</div>
                            </div>
                        @endif
                    </div>

                    @if ($tournament->description)
                        <p class="card-text" style="margin-top: 16px;">{{ $tournament->description }}</p>
                    @endif
                </div>
            </section>

            <section class="page-section">
                <x-tournament-published-details :tournament="$tournament" />
            </section>

            @if (filled($tournament->venue))
                <section class="page-section">
                    <x-venue-map :venue="\App\Support\Barangays::mapQuery($tournament->venue)" :latitude="$tournament->venue_lat" :longitude="$tournament->venue_lng" />
                </section>
            @endif

            @unless ($isAssigned)
                <section class="page-section" data-own-team>
                    <div class="card">
                        <h2 class="card-title">
                            <i class="fa-solid fa-people-group" aria-hidden="true"></i>
                            Your team
                        </h2>

                        @if ($team)
                            <p class="card-text">
                                <strong>{{ $team->name }}</strong>
                                @if ($team->short_name) ({{ $team->short_name }}) @endif
                                — {{ $team->approved_players_count }} / {{ \App\Support\RosterRules::maxPlayers() }} players on the roster
                                (minimum {{ \App\Support\RosterRules::minPlayers() }}).
                            </p>
                            <p class="card-text">Players can request to join your team once you have applied. You will enter this team when you apply.</p>

                            @if (\App\Support\TournamentApplications::teamDeletionProblems(auth()->user(), $team) === [])
                                <form method="POST" action="{{ route('manager.open-tournaments.team.destroy', [$tournament, $team]) }}" class="inline-form"
                                      data-confirm="Delete {{ $team->name }}? This cannot be undone."
                                      data-confirm-title="Delete team?"
                                      data-confirm-action="Delete team"
                                      data-confirm-variant="danger">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="button button-light button-sm" data-loading-text="Deleting…">
                                        <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                        Delete team
                                    </button>
                                </form>
                            @endif

                            @include('teams._payment', ['team' => $team])
                        @else
                            <p class="card-text">You need your own team in this tournament before you can apply.</p>

                            <form method="POST" action="{{ route('manager.open-tournaments.team.store', $tournament) }}" class="form-grid">
                                @csrf
                                <div class="field @error('name') has-error @enderror">
                                    <label for="team_name">Team name *</label>
                                    <input id="team_name" name="name" type="text" maxlength="255" required value="{{ old('name') }}">
                                    @error('name') <div class="field-error">{{ $message }}</div> @enderror
                                </div>
                                <div class="field @error('short_name') has-error @enderror">
                                    <label for="team_short_name">Short name <span class="optional">(optional)</span></label>
                                    <input id="team_short_name" name="short_name" type="text" maxlength="20" value="{{ old('short_name') }}">
                                    @error('short_name') <div class="field-error">{{ $message }}</div> @enderror
                                </div>
                                <div class="form-actions field-full">
                                    <button type="submit" class="button button-primary" data-loading-text="Creating team…">
                                        <i class="fa-solid fa-plus" aria-hidden="true"></i>
                                        Create team
                                    </button>
                                </div>
                            </form>
                        @endif
                    </div>
                </section>
            @endunless

            <section class="page-section">
                <div class="card card-ring">
                    @if ($isAssigned)
                        <h2 class="card-title">You are assigned to this tournament</h2>

                        <p class="card-text">
                            An administrator has already given you access to this tournament's workspace.
                        </p>

                        <div class="card-footer">
                            <form method="POST" action="{{ route('tournaments.select', $tournament) }}" class="inline-form">
                                @csrf
                                <button type="submit" class="button button-primary" data-loading-text="Opening…">
                                    Open workspace
                                    <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                                </button>
                            </form>
                        </div>
                    @elseif ($application?->status === 'pending')
                        <h2 class="card-title">Application pending</h2>

                        <p class="card-text">
                            Your application is waiting for an administrator's review. You will get access to
                            this tournament's workspace only if it is approved.
                        </p>
                    @elseif ($application?->status === 'rejected')
                        <h2 class="card-title">Application rejected</h2>

                        <p class="card-text">
                            An administrator rejected your application to take part in this tournament.
                            You can fix the issue (for example, upload a missing or corrected proof of payment above)
                            and apply again. A new application is reviewed from the start.
                        </p>

                        @if ($application->admin_review_note)
                            <div class="note">
                                Reason: {{ $application->admin_review_note }}
                            </div>
                        @endif

                        @include('manager.open-tournaments._apply-checklist', ['team' => $team, 'problems' => $reapplyProblems])

                        @if ($reapplyProblems === [])
                            <div class="card-footer" data-reapply>
                                <form method="POST" action="{{ route('manager.open-tournaments.apply', $tournament) }}" class="inline-form">
                                    @csrf
                                    <button type="submit" class="button button-primary" data-loading-text="Submitting…">
                                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                                        Apply again
                                    </button>
                                </form>
                            </div>
                        @else
                            <div class="note" style="border-left-color: var(--amber);">
                                <strong>You cannot apply again yet.</strong>
                                {{ implode(' ', $reapplyProblems) }}
                            </div>
                        @endif
                    @elseif ($application?->status === 'conflict')
                        <h2 class="card-title">Application closed: schedule conflict</h2>

                        <p class="card-text">
                            This application was closed because another tournament you applied to, with
                            overlapping dates, was approved. You can apply again if you become eligible,
                            for example once your team has been eliminated from that tournament.
                        </p>

                        @if ($application->admin_review_note)
                            <div class="note">
                                Reason: {{ $application->admin_review_note }}
                            </div>
                        @endif

                        @include('manager.open-tournaments._apply-checklist', ['team' => $team, 'problems' => $reapplyProblems])

                        @if ($reapplyProblems === [])
                            <p class="card-text" style="margin-top: 12px;">
                                You are eligible again, so you can resubmit this application. It still needs
                                an administrator's approval.
                            </p>

                            <div class="card-footer">
                                <form method="POST" action="{{ route('manager.open-tournaments.apply', $tournament) }}" class="inline-form">
                                    @csrf
                                    <button type="submit" class="button button-primary" data-loading-text="Submitting…">
                                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                                        Apply again
                                    </button>
                                </form>
                            </div>
                        @else
                            <div class="note" style="border-left-color: var(--amber);">
                                <strong>You cannot apply again yet.</strong>
                                {{ implode(' ', $reapplyProblems) }}
                            </div>
                        @endif
                    @else
                        <h2 class="card-title">Take part in this tournament</h2>

                        <p class="card-text">
                            Participation requires admin approval. Submitting a request does not give you
                            access to the tournament until an administrator approves it.
                        </p>

                        @include('manager.open-tournaments._apply-checklist', ['team' => $team, 'problems' => $applyProblems])

                        <div class="card-footer">
                            @if ($applyProblems === [])
                                <form method="POST" action="{{ route('manager.open-tournaments.apply', $tournament) }}" class="inline-form">
                                    @csrf
                                    <button type="submit" class="button button-primary" data-loading-text="Submitting…">
                                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                                        Request to participate
                                    </button>
                                </form>
                            @else
                                <button type="button" class="button button-primary" disabled aria-disabled="true" data-apply-disabled>
                                    <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                                    Request to participate
                                </button>
                            @endif

                            <a href="{{ route('public.tournament', $tournament) }}" class="button button-light">
                                View public page
                            </a>
                        </div>
                    @endif
                </div>
            </section>
        </div>
    </div>
@endsection
