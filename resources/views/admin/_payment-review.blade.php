{{--
    Admin inspection and verification of a team's entry fee proof of payment
    (S4.3). Used on the team applications and manager applications pages.
    Expects: $team (with tournament and payment loaded).

    The proof is served only by the authorized payments.proof route (admins
    and the team's manager); there is no public URL to the file. Uploading a
    proof never verifies it: the admin decides with Verify / Reject below.
--}}
@if (\App\Models\Tournament::supportsEntryFee() && $team->tournament)
    @php
        $payment = $team->payment;
        $proofUrl = $payment ? route('payments.proof', $payment) : null;
        $isImage = $payment && str_starts_with((string) $payment->proof_mime, 'image/');
        $dialogId = 'proof-dialog-' . $team->id;
    @endphp

    <div class="payment-review" data-payment-review="{{ $team->id }}">
        @if (!$team->tournament->requiresPayment())
            <div class="detail-label">Entry fee</div>
            <p class="card-text">Free tournament: no proof of payment is required.</p>
        @else
            <div class="detail-label">Entry fee ({{ $team->tournament->formattedEntryFee() }}) &middot; Proof of payment</div>

            @if (!$payment)
                <div class="note payment-proof-missing" data-payment-missing>
                    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                    <strong>No proof of payment uploaded.</strong>
                    The team cannot be approved until a proof is uploaded and verified.
                </div>
            @else
                <div class="detail-value">
                    <span class="badge badge-{{ $payment->status }}">{{ $payment->statusLabel() }}</span>
                    @if ($payment->submitted_at)
                        <span class="muted">submitted {{ $payment->submitted_at->timezone(config('app.tournament_timezone', 'Asia/Manila'))->format('M d, Y h:i A') }}</span>
                    @endif
                </div>

                @if ($isImage)
                    {{-- Thumbnail: opens a larger view; without JavaScript, the link opens the image in a new tab. --}}
                    <a href="{{ $proofUrl }}" target="_blank" rel="noopener" class="payment-proof-thumb"
                       data-dialog-open="{{ $dialogId }}"
                       aria-label="Enlarge proof of payment for {{ $team->name }}">
                        <img src="{{ $proofUrl }}" alt="Proof of payment submitted by {{ $team->name }}" loading="lazy">
                        <span class="payment-proof-zoom"><i class="fa-solid fa-magnifying-glass-plus" aria-hidden="true"></i> Click to enlarge</span>
                    </a>

                    <dialog id="{{ $dialogId }}" class="payment-proof-dialog" aria-label="Proof of payment for {{ $team->name }}">
                        <div class="payment-proof-dialog-bar">
                            <strong>{{ $team->name }}: proof of payment</strong>
                            <span>
                                <a href="{{ $proofUrl }}" target="_blank" rel="noopener" class="button button-light button-sm">
                                    <i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i>
                                    Open in new tab
                                </a>
                                <button type="button" class="button button-dark button-sm" data-dialog-close>
                                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                    Close
                                </button>
                            </span>
                        </div>
                        <img src="{{ $proofUrl }}" alt="Proof of payment submitted by {{ $team->name }} (full size)" loading="lazy">
                    </dialog>
                @endif

                <div class="button-row" style="margin-top: 8px;">
                    <a href="{{ $proofUrl }}" target="_blank" rel="noopener" class="button button-light button-sm" data-proof-open>
                        <i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i>
                        {{ $isImage ? 'Open image in new tab' : 'Open proof file' }}
                    </a>
                </div>

                @if ($payment->admin_note)
                    <div class="card-text">Note: {{ $payment->admin_note }}</div>
                @endif

                @if ($payment->status === 'pending')
                    <div class="grid grid-2" style="margin-top: 10px;">
                        <form method="POST" action="{{ route('admin.payments.approve', $payment) }}" class="field"
                              data-confirm="Mark the entry fee as verified for {{ $team->name }}? Only do this after inspecting the proof."
                              data-confirm-title="Verify payment?"
                              data-confirm-action="Verify payment">
                            @csrf
                            @method('PATCH')
                            <input type="text" name="admin_note" maxlength="1000" placeholder="Optional note" aria-label="Optional verification note">
                            <button type="submit" class="button button-success button-sm" data-loading-text="Verifying…">
                                <i class="fa-solid fa-check" aria-hidden="true"></i>
                                Verify payment
                            </button>
                        </form>

                        <form method="POST" action="{{ route('admin.payments.reject', $payment) }}" class="field"
                              data-confirm="Reject this payment proof? The manager will see your reason and can upload a new one."
                              data-confirm-title="Reject payment?"
                              data-confirm-action="Reject payment"
                              data-confirm-variant="danger">
                            @csrf
                            @method('PATCH')
                            <input type="text" name="admin_note" maxlength="1000" required placeholder="Reason (required)" aria-label="Reason for rejecting the payment">
                            <button type="submit" class="button button-danger button-sm" data-loading-text="Rejecting…">
                                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                Reject payment
                            </button>
                        </form>
                    </div>
                @endif
            @endif
        @endif
    </div>
@endif
