{{--
    Shared tournament detail fields for the admin create and edit forms.
    Expects: $venueSupported (bool), $prizePoolSupported (bool), $formatsSupported (bool), and optionally $tournament (edit) — null when creating.
--}}
@php
    $tournament = $tournament ?? null;
@endphp

<h2 class="form-section-title">
    <i class="fa-solid fa-trophy" aria-hidden="true"></i>
    Tournament details
</h2>

<p class="field-hint" style="margin-bottom: 16px;" data-required-legend>
    Fields marked * are required. Number of groups and qualifiers per group are required for the combination format;
    an age range is required once an age category is chosen.
</p>

<div class="form-grid">
    <div class="field field-full @error('name') has-error @enderror">
        <label for="name"><i class="fa-solid fa-heading" aria-hidden="true"></i> Tournament name *</label>
        <input id="name" name="name" type="text" value="{{ old('name', $tournament?->name) }}" placeholder="e.g. 2026 Alangalang Inter-Barangay Basketball League" maxlength="255" required>
        @error('name') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    @php
        $currentType = old('type', $tournament?->type ?? 'inter_barangay');
    @endphp

    <div class="field field-full @error('type') has-error @enderror">
        <label for="type"><i class="fa-solid fa-layer-group" aria-hidden="true"></i> Tournament type *</label>
        <select id="type" name="type" required>
            <option value="">Select tournament type</option>
            <option value="inter_zone" @selected($currentType === 'inter_zone')>Inter-Zone</option>
            <option value="inter_barangay" @selected($currentType === 'inter_barangay')>Inter-Barangay</option>
            <option value="inter_town" @selected($currentType === 'inter_town')>Inter-Town</option>
        </select>
        @error('type') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    @if ($formatsSupported ?? false)
    @php
        // Existing tournaments may have no format yet: nothing is preselected then.
        $currentTournamentFormat = old('tournament_format', $tournament?->tournament_format);
        $currentFinalsFormat = old('finals_format', $tournament?->finals_format);
    @endphp

    <div class="field @error('tournament_format') has-error @enderror">
        <label for="tournament_format"><i class="fa-solid fa-sitemap" aria-hidden="true"></i> Tournament format *</label>
        <select id="tournament_format" name="tournament_format" required>
            <option value="">Select tournament format</option>
            @foreach (\App\Models\Tournament::TOURNAMENT_FORMATS as $value => $label)
                <option value="{{ $value }}" @selected($currentTournamentFormat === $value)>{{ $label }}</option>
            @endforeach
        </select>
        @error('tournament_format') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    <div class="field @error('finals_format') has-error @enderror">
        <label for="finals_format"><i class="fa-solid fa-medal" aria-hidden="true"></i> Finals format *</label>
        <select id="finals_format" name="finals_format" required>
            <option value="">Select finals format</option>
            @foreach (\App\Models\Tournament::FINALS_FORMATS as $value => $label)
                <option value="{{ $value }}" @selected($currentFinalsFormat === $value)>{{ $label }}</option>
            @endforeach
        </select>
        @error('finals_format') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    @if (\App\Models\Bracket::supported())
    <div class="field @error('group_count') has-error @enderror">
        <label for="group_count"><i class="fa-solid fa-table-cells-large" aria-hidden="true"></i> Number of groups <span class="optional">(required for combination format)</span></label>
        <input id="group_count" name="group_count" type="number" data-required-if="tournament_format=combination" min="2" max="16" step="1" value="{{ old('group_count', $tournament?->group_count) }}" placeholder="e.g. 2">
        @error('group_count') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    <div class="field @error('qualifiers_per_group') has-error @enderror">
        <label for="qualifiers_per_group"><i class="fa-solid fa-arrow-up-right-dots" aria-hidden="true"></i> Qualifiers per group <span class="optional">(required for combination format)</span></label>
        <input id="qualifiers_per_group" name="qualifiers_per_group" type="number" data-required-if="tournament_format=combination" min="1" max="8" step="1" value="{{ old('qualifiers_per_group', $tournament?->qualifiers_per_group) }}" placeholder="e.g. 2">
        @error('qualifiers_per_group') <div class="field-error">{{ $message }}</div> @enderror
        <div class="field-hint">Required for the combination format: teams are randomly split into groups, and the top teams of each group enter the knockout bracket.</div>
    </div>
    @endif
    @endif

    @if ($venueSupported ?? false)
    @php
        $currentVenue = old('venue', $tournament?->venue);
        // A venue saved before the barangay list existed is kept as an option
        // so editing never erases it silently.
        $legacyVenue = filled($tournament?->venue) && !\App\Support\Barangays::isBarangay($tournament->venue)
            ? $tournament->venue
            : null;
    @endphp

    <div class="field field-full @error('venue') has-error @enderror">
        <label for="venue"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> Primary venue <span class="optional">(optional)</span></label>
        <select id="venue" name="venue" aria-describedby="venue-hint">
            <option value="">Select a barangay</option>
            @if ($legacyVenue)
                <option value="{{ $legacyVenue }}" @selected($currentVenue === $legacyVenue)>{{ $legacyVenue }} (current value, not in list)</option>
            @endif
            @foreach (\App\Support\Barangays::ALL as $barangay)
                <option value="{{ $barangay }}" @selected($currentVenue === $barangay)>{{ $barangay }}</option>
            @endforeach
        </select>
        @error('venue') <div class="field-error">{{ $message }}</div> @enderror
        <div class="field-hint" id="venue-hint">
            A barangay in {{ \App\Support\Barangays::MUNICIPALITY }}. Individual games can still have their own venue.
            @if ($legacyVenue)
                This tournament's current venue was entered before the barangay list; it is kept unless you choose a barangay or clear it.
            @endif
        </div>
    </div>

    @if (\App\Models\Tournament::supportsVenuePin())
    <div class="field field-full @error('map_pin') has-error @enderror">
        <label for="map_pin"><i class="fa-solid fa-map-pin" aria-hidden="true"></i> Map pin <span class="optional">(optional)</span></label>
        <input id="map_pin" name="map_pin" type="text" inputmode="url" autocomplete="off"
               value="{{ old('map_pin', $tournament?->venuePinText()) }}"
               placeholder="Paste a Google Maps link, or type: 11.2041, 124.8504" aria-describedby="map-pin-hint">
        @error('map_pin') <div class="field-error">{{ $message }}</div> @enderror
        <div class="field-hint" id="map-pin-hint">
            In Google Maps, long-press the court to drop a pin, then copy the coordinates.
            Directions then go to this exact spot. Short maps.app.goo.gl links: open them and copy the full URL instead.
        </div>
    </div>
    @endif
    @endif

    @if ($prizePoolSupported ?? false)
    <div class="field field-full @error('prize_pool') has-error @enderror">
        <label for="prize_pool"><i class="fa-solid fa-sack-dollar" aria-hidden="true"></i> Prize pool (₱) <span class="optional">(optional)</span></label>
        <input id="prize_pool" name="prize_pool" type="number" min="0" max="9999999999.99" step="0.01" value="{{ old('prize_pool', $tournament?->prize_pool) }}" placeholder="e.g. 50000">
        @error('prize_pool') <div class="field-error">{{ $message }}</div> @enderror
        <div class="field-hint">Total prize money in Philippine pesos. Leave blank if there is no prize pool or it has not been announced.</div>
    </div>
    @endif

    <div class="field @error('start_date') has-error @enderror">
        <label for="start_date"><i class="fa-regular fa-calendar" aria-hidden="true"></i> Start date *</label>
        <input id="start_date" name="start_date" type="date" value="{{ old('start_date', $tournament?->start_date?->format('Y-m-d')) }}" required>
        @error('start_date') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    <div class="field @error('end_date') has-error @enderror">
        <label for="end_date"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i> End date *</label>
        <input id="end_date" name="end_date" type="date" value="{{ old('end_date', $tournament?->end_date?->format('Y-m-d')) }}" required data-after-or-equal="start_date">
        @error('end_date') <div class="field-error">{{ $message }}</div> @enderror
        <div class="field-hint">The end date cannot be earlier than the start date.</div>
    </div>

    <div class="field field-full @error('description') has-error @enderror">
        <label for="description"><i class="fa-solid fa-align-left" aria-hidden="true"></i> Description</label>
        <textarea id="description" name="description" placeholder="Add tournament rules, venue details, or other information...">{{ old('description', $tournament?->description) }}</textarea>
        @error('description') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    @if (\App\Models\Tournament::supportsEntryFee())
    <div class="field field-full @error('entry_fee') has-error @enderror">
        <label for="entry_fee"><i class="fa-solid fa-money-bill-wave" aria-hidden="true"></i> Entry fee (₱)</label>
        <input id="entry_fee" name="entry_fee" type="number" min="0" max="99999999.99" step="0.01" value="{{ old('entry_fee', $tournament?->entry_fee ?? 0) }}" placeholder="0 for free">
        @error('entry_fee') <div class="field-error">{{ $message }}</div> @enderror
        <div class="field-hint">Use 0 for a free tournament. When there is a fee, teams must upload proof of payment and an administrator must verify it before the team can be approved.</div>
    </div>
    @endif

    @if ($eligibilitySupported ?? false)
    @php
        $currentAgeCategory = old('age_category', $tournament?->age_category);
    @endphp

    <div class="field field-full @error('age_category') has-error @enderror">
        <label for="age_category"><i class="fa-solid fa-children" aria-hidden="true"></i> Age category <span class="optional">(optional)</span></label>
        <select id="age_category" name="age_category" data-required-with="min_age,max_age">
            <option value="">No age category (open to all ages)</option>
            @foreach (\App\Models\Tournament::AGE_CATEGORIES as $value => $label)
                <option value="{{ $value }}" @selected($currentAgeCategory === $value)>{{ $label }}</option>
            @endforeach
            @if ($legacyCategory = \App\Models\Tournament::LEGACY_AGE_CATEGORIES[$tournament?->age_category ?? ''] ?? null)
                <option value="{{ $tournament->age_category }}" @selected($currentAgeCategory === $tournament->age_category)>{{ $legacyCategory }} (current value, no longer offered)</option>
            @endif
        </select>
        @error('age_category') <div class="field-error">{{ $message }}</div> @enderror
        <div class="field-hint">When a category is chosen, set the eligible age range. Ages are counted on the tournament start date.</div>
    </div>

    <div class="field @error('min_age') has-error @enderror">
        <label for="min_age"><i class="fa-solid fa-arrow-down-1-9" aria-hidden="true"></i> Minimum age</label>
        <input id="min_age" name="min_age" type="number" data-required-with="age_category" min="1" max="99" step="1" value="{{ old('min_age', $tournament?->min_age) }}" placeholder="e.g. 13">
        @error('min_age') <div class="field-error">{{ $message }}</div> @enderror
    </div>

    <div class="field @error('max_age') has-error @enderror">
        <label for="max_age"><i class="fa-solid fa-arrow-up-9-1" aria-hidden="true"></i> Maximum age</label>
        <input id="max_age" name="max_age" type="number" data-required-with="age_category" data-gte="min_age" min="1" max="99" step="1" value="{{ old('max_age', $tournament?->max_age) }}" placeholder="e.g. 17">
        @error('max_age') <div class="field-error">{{ $message }}</div> @enderror
        <div class="field-hint">Must be greater than or equal to the minimum age.</div>
    </div>

    <div class="field field-full @error('rules') has-error @enderror">
        <label for="rules"><i class="fa-solid fa-scale-balanced" aria-hidden="true"></i> Rules and restrictions <span class="optional">(optional)</span></label>
        <textarea id="rules" name="rules" maxlength="10000" placeholder="e.g. Players must present a valid ID. No player may join two teams...">{{ old('rules', $tournament?->rules) }}</textarea>
        @error('rules') <div class="field-error">{{ $message }}</div> @enderror
        <div class="field-hint">Shown to managers and on the public tournament page.</div>
    </div>
    @endif
</div>
