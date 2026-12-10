{{--
    Shared announcement fields for the admin create and edit forms.
    Expects: $tournaments, and optionally $announcement (edit).
--}}
@php
    $announcement = $announcement ?? null;
    $currentStatus = old('status', $announcement?->status ?? 'draft');
    $currentTournament = (string) old('tournament_id', $announcement?->tournament_id);
@endphp

<div class="form-grid">
    <div class="field field-full @error('title') has-error @enderror">
        <label for="title"><i class="fa-solid fa-heading" aria-hidden="true"></i> Title *</label>
        <input id="title" name="title" type="text" maxlength="150" required value="{{ old('title', $announcement?->title) }}" placeholder="e.g. Opening ceremony moved to Saturday">
        @error('title') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    <div class="field field-full @error('body') has-error @enderror">
        <label for="body"><i class="fa-solid fa-align-left" aria-hidden="true"></i> Message *</label>
        <textarea id="body" name="body" maxlength="5000" required rows="7" placeholder="Write the announcement…">{{ old('body', $announcement?->body) }}</textarea>
        @error('body') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    <div class="field @error('tournament_id') has-error @enderror">
        <label for="tournament_id"><i class="fa-solid fa-trophy" aria-hidden="true"></i> Tournament <span class="optional">(optional)</span></label>
        <select id="tournament_id" name="tournament_id">
            <option value="">General announcement (all tournaments)</option>
            @foreach ($tournaments as $tournament)
                <option value="{{ $tournament->id }}" @selected($currentTournament === (string) $tournament->id)>{{ $tournament->name }}</option>
            @endforeach
        </select>
        @error('tournament_id') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    <div class="field @error('status') has-error @enderror">
        <label for="status"><i class="fa-solid fa-eye" aria-hidden="true"></i> Status *</label>
        <select id="status" name="status" required>
            @foreach (\App\Models\Announcement::STATUSES as $value => $label)
                <option value="{{ $value }}" @selected($currentStatus === $value)>{{ $label }}</option>
            @endforeach
        </select>
        @error('status') <div class="field-error">{{ $message }}</div> @enderror
        <div class="field-hint">Drafts are visible only to administrators. Published announcements appear on the public site and to team managers.</div>
    </div>
</div>
