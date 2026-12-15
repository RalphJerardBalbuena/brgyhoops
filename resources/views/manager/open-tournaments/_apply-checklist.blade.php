{{--
    What still blocks applying, shown before the Apply button. Display only:
    TournamentApplications::submissionProblems() rechecks on the server.
    Expects: $team (nullable), $problems (array of reasons).
--}}
@php
    $needsProof = $team && \App\Models\Tournament::supportsEntryFee() && $team->tournament?->requiresPayment();
    $hasProof = $team && \App\Support\TournamentApplications::hasUsableProof($team);
@endphp

<ul class="apply-checklist" data-apply-checklist>
    <li class="{{ $team ? 'is-done' : 'is-missing' }}">
        <i class="fa-solid {{ $team ? 'fa-circle-check' : 'fa-circle-xmark' }}" aria-hidden="true"></i>
        <span>Team created</span>
    </li>
    @if (! $team || $needsProof)
        <li class="{{ $hasProof ? 'is-done' : 'is-missing' }}" data-check-proof="{{ $hasProof ? 'ok' : 'missing' }}">
            <i class="fa-solid {{ $hasProof ? 'fa-circle-check' : 'fa-circle-xmark' }}" aria-hidden="true"></i>
            <span>
                Proof of payment uploaded
                @if ($team && ! $hasProof)
                    — <a href="#team-payment-{{ $team->id }}">upload it above</a>
                @endif
            </span>
        </li>
    @endif
</ul>

@if ($problems !== [])
    <p class="card-text apply-blocked" data-apply-reason>
        <strong>You cannot apply yet:</strong> {{ implode(' ', $problems) }}
    </p>
@endif