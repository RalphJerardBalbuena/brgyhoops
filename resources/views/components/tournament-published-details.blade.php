{{--
    Published tournament details safe for every audience (S4.1, S4.4, S4.10):
    format, age category/range, entry fee, and rules. Contains no private
    data. Rules are escaped and only line breaks are preserved.
--}}
@props(['tournament'])

@php
    $details = array_filter([
        'Tournament format' => $tournament->tournamentFormatLabel(),
        'Finals format' => $tournament->finalsFormatLabel(),
        'Age category' => $tournament->ageCategoryLabel(),
        'Age requirement' => $tournament->ageRequirementLabel()
            ? $tournament->ageRequirementLabel() . ' (age on ' . ($tournament->start_date?->format('M j, Y') ?? 'the start date') . ')'
            : null,
        'Entry fee' => method_exists($tournament, 'formattedEntryFee') ? $tournament->formattedEntryFee() : null,
    ]);
@endphp

@if ($details !== [] || filled($tournament->rules))
    <div class="card" data-published-details>
        <h2 class="card-title">
            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
            Eligibility &amp; Rules
        </h2>

        @if ($details !== [])
            <div class="details">
                @foreach ($details as $label => $value)
                    <div>
                        <div class="detail-label">{{ $label }}</div>
                        <div class="detail-value">{{ $value }}</div>
                    </div>
                @endforeach
            </div>
        @endif

        @if (filled($tournament->rules))
            <div class="detail-label" style="margin-top: 16px;">Rules and restrictions</div>
            <div class="card-text tournament-rules">{!! nl2br(e($tournament->rules)) !!}</div>
        @endif
    </div>
@endif
