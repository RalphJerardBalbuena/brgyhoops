{{--
    S4.3: the manager's entry fee payment status and proof upload for their
    own team. Expects: $team (with tournament). Only rendered for the team's
    manager; the proof link goes through the authorized proof route.
--}}
@if (\App\Models\Tournament::supportsEntryFee() && $team->tournament?->requiresPayment())
    @php
        $payment = $team->payment;
        $canSubmit = \App\Support\TeamPayments::submissionProblems(auth()->user(), $team) === [];
    @endphp

    <div class="note" style="border-left-color: {{ $payment?->status === 'approved' ? 'var(--green)' : 'var(--amber)' }};" id="team-payment-{{ $team->id }}" data-team-payment="{{ $team->id }}">
        <strong>Entry fee:</strong> {{ $team->tournament->formattedEntryFee() }} —
        @if ($payment)
            <span class="badge badge-{{ $payment->status }}">{{ $payment->statusLabel() }}</span>
            <a href="{{ route('payments.proof', $payment) }}" target="_blank" rel="noopener">View my proof</a>
            @if ($payment->status === 'rejected' && $payment->admin_note)
                <div>Reason: {{ $payment->admin_note }}</div>
            @endif
        @else
            no proof of payment submitted yet. Your team cannot be approved until the payment is verified.
        @endif

        @if ($canSubmit)
            <form method="POST" action="{{ route('manager.teams.payment.store', $team) }}" enctype="multipart/form-data" class="payment-proof-form" data-max-bytes="{{ \App\Support\TeamPayments::MAX_KILOBYTES * 1024 }}">
                @csrf
                <label for="proof-{{ $team->id }}">{{ $payment ? 'Upload a new proof' : 'Upload proof of payment' }} (photo, screenshot or PDF, max 10 MB)</label>
                <input id="proof-{{ $team->id }}" name="proof" type="file" accept="image/*,application/pdf" required>
                <div class="field-error" data-proof-client-error hidden></div>
                @error('proof') <div class="field-error">{{ $message }}</div> @enderror
                <button type="submit" class="button button-primary button-sm" data-loading-text="Uploading…">
                    <i class="fa-solid fa-upload" aria-hidden="true"></i>
                    Submit proof
                </button>
            </form>
        @endif
    </div>
@endif
