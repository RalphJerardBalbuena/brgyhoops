{{--
    S4.6/S4.7: the complete submitted player list for admin review — every
    player request with its status, age eligibility, and any rejection reason.
    Admin-only (birthdate-derived ages are never shown elsewhere).
    Expects: $team with submittedPlayers and tournament loaded.
--}}
@php
    $tournament = $team->tournament;
    $canReviewPlayers = in_array($team->application_status, \App\Support\RosterRules::PLAYER_REVIEW_STATUSES, true);
    $statusLabels = [
        'approved' => 'On roster',
        'pending' => 'Awaiting manager',
        'rejected' => 'Declined by manager',
        \App\Support\RosterRules::ADMIN_REJECTED => 'Rejected by admin',
    ];
@endphp

<div style="margin-top: 16px;" data-submitted-players="{{ $team->id }}">
    <div class="detail-label">
        Submitted players ({{ $team->submittedPlayers->count() }}) —
        roster {{ $team->roster->count() }} / {{ \App\Support\RosterRules::maxPlayers() }}, min {{ \App\Support\RosterRules::minPlayers() }}
    </div>

    @if ($team->submittedPlayers->isEmpty())
        <p class="card-text">No players have been submitted.</p>
    @else
        <table class="table" style="width: 100%;">
            <thead>
                <tr>
                    <th scope="col">Player</th>
                    <th scope="col">Age at start</th>
                    <th scope="col">Status</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($team->submittedPlayers as $player)
                    @php
                        $pivotStatus = $player->pivot->status;
                        $ageProblem = $tournament?->ageEligibilityProblem($player);
                    @endphp
                    <tr>
                        <td>{{ $player->name }}</td>
                        <td>
                            @if ($player->birthdate && $tournament)
                                {{ $player->ageOn($tournament->start_date ?? \App\Models\Tournament::today()) }}
                            @else
                                <span class="optional">No birthdate</span>
                            @endif
                            @if ($ageProblem && $pivotStatus !== \App\Support\RosterRules::ADMIN_REJECTED)
                                <div class="field-error">Not age-eligible</div>
                            @endif
                        </td>
                        <td>
                            <span class="badge badge-{{ $pivotStatus === 'approved' ? 'approved' : ($pivotStatus === 'pending' ? 'pending' : 'rejected') }}">
                                {{ $statusLabels[$pivotStatus] ?? ucfirst($pivotStatus) }}
                            </span>
                            @if ($pivotStatus === \App\Support\RosterRules::ADMIN_REJECTED && $player->pivot->rejection_reason)
                                <div class="card-text">Reason: {{ $player->pivot->rejection_reason }}</div>
                            @endif
                        </td>
                        <td>
                            @if ($canReviewPlayers && in_array($pivotStatus, ['approved', 'pending'], true))
                                <form method="POST"
                                      action="{{ route('admin.team-applications.players.reject', ['team' => $team->id, 'playerId' => $player->id]) }}"
                                      class="field"
                                      data-confirm="Reject {{ $player->name }} from {{ $team->name }}? Only this player is rejected; the team stays in review."
                                      data-confirm-title="Reject this player?"
                                      data-confirm-action="Reject player"
                                      data-confirm-variant="danger">
                                    @csrf
                                    @method('PATCH')
                                    <label for="reject-player-{{ $team->id }}-{{ $player->id }}" class="sr-only">Reason for rejecting {{ $player->name }}</label>
                                    <input id="reject-player-{{ $team->id }}-{{ $player->id }}" name="rejection_reason" type="text" maxlength="1000" required placeholder="Reason (required)">
                                    <button type="submit" class="button button-danger button-sm" data-loading-text="Rejecting…">
                                        <i class="fa-solid fa-user-xmark" aria-hidden="true"></i>
                                        Reject player
                                    </button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($canReviewPlayers)
        <form method="POST" action="{{ route('admin.team-applications.replacement-deadline', $team) }}" class="field" style="margin-top: 12px;">
            @csrf
            @method('PATCH')
            <label for="deadline-{{ $team->id }}">Player replacement deadline (Philippine time)</label>
            <input id="deadline-{{ $team->id }}" name="replacement_deadline" type="datetime-local" required
                   value="{{ \App\Support\RosterRules::localDeadline($team)?->format('Y-m-d\TH:i') }}">
            <button type="submit" class="button button-light button-sm" data-loading-text="Saving…">
                <i class="fa-regular fa-clock" aria-hidden="true"></i>
                {{ $team->replacement_deadline ? 'Change deadline' : 'Set deadline' }}
            </button>
        </form>

        @if ($reviewProblems = \App\Support\RosterRules::reviewProblems($team))
            <div class="note" style="border-left-color: var(--amber);" data-roster-review>
                <strong>Roster needs admin review:</strong> {{ implode(' ', $reviewProblems) }}
                The team cannot be newly scheduled or drawn into a bracket until this is resolved.
                @if ($team->application_status === 'approved')
                    You can set a replacement deadline, or reject the team below.
                @endif
            </div>

            @if ($team->application_status === 'approved')
                <form method="POST" action="{{ route('admin.team-applications.reject', $team) }}" class="field"
                      data-confirm="Reject {{ $team->name }}? It is approved but its roster no longer meets the rules. The manager will see your reason."
                      data-confirm-title="Reject this approved team?"
                      data-confirm-action="Reject team"
                      data-confirm-variant="danger">
                    @csrf
                    @method('PATCH')
                    <label for="reject-approved-{{ $team->id }}">Reason for rejecting the team</label>
                    <input id="reject-approved-{{ $team->id }}" name="admin_review_note" type="text" maxlength="1000" required>
                    <button type="submit" class="button button-danger button-sm" data-loading-text="Rejecting…">Reject team</button>
                </form>
            @endif
        @endif

        @if ($deadlineProblems = \App\Support\RosterRules::postDeadlineProblems($team))
            <div class="note" style="border-left-color: var(--amber);" data-needs-admin-review>
                <strong>Needs admin review:</strong> {{ implode(' ', $deadlineProblems) }}
                Decide whether to extend the deadline, approve, or reject the team.
            </div>
        @endif
    @endif
</div>
