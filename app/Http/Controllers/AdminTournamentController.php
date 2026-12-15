<?php

namespace App\Http\Controllers;

use App\Models\Bracket;
use App\Models\Tournament;
use App\Support\Barangays;
use App\Support\GoogleMaps;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminTournamentController extends Controller
{
    /**
     * Field names as admins see them on the form, so server messages say
     * e.g. "The tournament format field is required." (they match the labels
     * the browser-side validation uses).
     */
    private const FIELD_NAMES = [
        'name' => 'tournament name',
        'type' => 'tournament type',
        'tournament_format' => 'tournament format',
        'finals_format' => 'finals format',
        'group_count' => 'number of groups',
        'qualifiers_per_group' => 'qualifiers per group',
        'venue' => 'primary venue',
        'map_pin' => 'map pin',
        'entry_fee' => 'entry fee',
        'prize_pool' => 'prize pool',
        'start_date' => 'start date',
        'end_date' => 'end date',
        'age_category' => 'age category',
        'min_age' => 'minimum age',
        'max_age' => 'maximum age',
        'rules' => 'rules',
        'description' => 'description',
    ];

    /**
     * Ensure only admins can manage tournaments.
     */
    private function authorizeAdmin(): void
    {
        abort_unless(
            auth()->check() && auth()->user()->role === 'admin',
            403,
            'Access denied. Administrators only.'
        );
    }

    /**
     * Display all tournaments.
     */
    public function index()
    {
        $this->authorizeAdmin();

        $tournaments = Tournament::withCount(['teams', 'games'])
            ->with('users')
            ->orderByDesc('created_at')
            ->get();

        return view('admin.tournaments.index', compact('tournaments'));
    }

    /**
     * Show the form to create a tournament.
     */
    public function create()
    {
        $this->authorizeAdmin();

        $venueSupported = Tournament::supportsVenue();
        $prizePoolSupported = Tournament::supportsPrizePool();
        $formatsSupported = Tournament::supportsFormats();
        $eligibilitySupported = Tournament::supportsEligibility();

        return view('admin.tournaments.create', compact('venueSupported', 'prizePoolSupported', 'formatsSupported', 'eligibilitySupported'));
    }

    /**
     * Store a tournament.
     *
     * No managers are assigned here: managers apply to open tournaments and
     * gain participation only when an admin approves their application.
     */
    public function store(Request $request)
    {
        $this->authorizeAdmin();

        $validated = $request->validate($this->tournamentRules(), [], self::FIELD_NAMES);

        $attributes = $this->tournamentAttributes($validated);

        // Only write the venue once the add_venue_to_tournaments migration has run,
        // so creating tournaments keeps working on an unmigrated database.
        if (Tournament::supportsVenue()) {
            $attributes['venue'] = $validated['venue'] ?? null;
        }

        if (Tournament::supportsVenuePin()) {
            $attributes += $this->venuePinAttributes($validated['map_pin'] ?? null);
        }

        // Same for the prize pool and its add_prize_pool_to_tournaments migration.
        if (Tournament::supportsPrizePool()) {
            $attributes['prize_pool'] = $validated['prize_pool'] ?? null;
        }

        // And for the formats and their add_formats_to_tournaments migration.
        if (Tournament::supportsFormats()) {
            $attributes['tournament_format'] = $validated['tournament_format'];
            $attributes['finals_format'] = $validated['finals_format'];
        }

        $attributes += $this->eligibilityAttributes($request, $validated);

        Tournament::create($attributes);

        return redirect()
            ->route('admin.tournaments.index')
            ->with(
                'success',
                'Tournament created successfully. Team managers can apply to take part while it is upcoming.'
            );
    }

    /**
     * Show the form to edit a tournament's details.
     */
    public function edit(Tournament $tournament)
    {
        $this->authorizeAdmin();

        $venueSupported = Tournament::supportsVenue();
        $prizePoolSupported = Tournament::supportsPrizePool();
        $formatsSupported = Tournament::supportsFormats();
        $eligibilitySupported = Tournament::supportsEligibility();

        return view('admin.tournaments.edit', compact('tournament', 'venueSupported', 'prizePoolSupported', 'formatsSupported', 'eligibilitySupported'));
    }

    /**
     * Update a tournament's details.
     *
     * Manager participation, teams, and games are left untouched.
     */
    public function update(Request $request, Tournament $tournament)
    {
        $this->authorizeAdmin();

        $validated = $request->validate($this->tournamentRules($tournament), [], self::FIELD_NAMES);

        $attributes = $this->tournamentAttributes($validated);

        // Only touch the venue when the column exists and the form sent it,
        // so an omitted field never clears a stored venue. A submitted blank
        // venue clears it, matching the create form's optional behavior.
        if (Tournament::supportsVenue() && $request->exists('venue')) {
            $attributes['venue'] = $validated['venue'] ?? null;
        }

        // The pin too: omitted keeps it, blank clears it.
        if (Tournament::supportsVenuePin() && $request->exists('map_pin')) {
            $attributes += $this->venuePinAttributes($validated['map_pin'] ?? null);
        }

        // The prize pool follows the same rule: omitted keeps it, blank clears it.
        if (Tournament::supportsPrizePool() && $request->exists('prize_pool')) {
            $attributes['prize_pool'] = $validated['prize_pool'] ?? null;
        }

        // Formats are required on every save, so a legacy tournament without
        // them gets real values the next time it is edited.
        if (Tournament::supportsFormats()) {
            $attributes['tournament_format'] = $validated['tournament_format'];
            $attributes['finals_format'] = $validated['finals_format'];
        }

        $attributes += $this->eligibilityAttributes($request, $validated);

        $tournament->update($attributes);

        return redirect()
            ->route('admin.tournaments.index')
            ->with('success', 'Tournament updated successfully.');
    }

    /**
     * Validation rules shared by creating and updating a tournament.
     *
     * @return array<string, array<int, mixed>>
     */
    private function tournamentRules(?Tournament $tournament = null): array
    {
        // Required once the format columns exist; before their migration runs
        // the fields are not shown, so they are not validated either.
        $formatRules = Tournament::supportsFormats()
            ? [
                'tournament_format' => ['required', Rule::in(array_keys(Tournament::TOURNAMENT_FORMATS))],
                'finals_format' => ['required', Rule::in(array_keys(Tournament::FINALS_FORMATS))],
            ]
            : [];

        // Age category and rules (S4.1, S4.4). A category is optional so
        // existing tournaments stay unrestricted; once chosen, its age range
        // is required and must be ordered.
        $eligibilityRules = Tournament::supportsEligibility()
            ? [
                // Category and age range go together: either all set or none.
                // "Other" is no longer offered; a record that already has a
                // legacy category may keep it unchanged when edited.
                'age_category' => ['nullable', 'required_with:min_age,max_age', Rule::in(array_merge(
                    array_keys(Tournament::AGE_CATEGORIES),
                    $tournament && array_key_exists((string) $tournament->age_category, Tournament::LEGACY_AGE_CATEGORIES)
                        ? [$tournament->age_category]
                        : []
                ))],
                'min_age' => ['nullable', 'required_with:age_category', 'integer', 'min:1', 'max:99'],
                'max_age' => ['nullable', 'required_with:age_category', 'integer', 'min:1', 'max:99', 'gte:min_age'],
                'rules' => ['nullable', 'string', 'max:10000'],
            ]
            : [];

        // S4.9: groups and qualifiers, required for the combination format.
        if (Bracket::supported() && Tournament::supportsFormats()) {
            $eligibilityRules['group_count'] = ['nullable', 'required_if:tournament_format,combination', 'integer', 'min:2', 'max:16'];
            $eligibilityRules['qualifiers_per_group'] = ['nullable', 'required_if:tournament_format,combination', 'integer', 'min:1', 'max:8'];
        }

        // S4.3: blank means free (₱0).
        if (Tournament::supportsEntryFee()) {
            $eligibilityRules['entry_fee'] = ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'];
        }

        return $formatRules + $eligibilityRules + [
            'name' => ['required', 'string', 'max:255'],
            'type' => [
                'required',
                Rule::in([
                    'inter_zone',
                    'inter_barangay',
                    'inter_town',
                ]),
            ],
            // S4.11: an Alangalang barangay, or the tournament's existing
            // (legacy free-text) venue left unchanged.
            // (Before the venue column exists the value is ignored, as before.)
            'venue' => Tournament::supportsVenue()
                ? ['nullable', 'string', 'max:255', Rule::in(Barangays::allowedVenues($tournament?->venue))]
                : ['nullable', 'string', 'max:255'],
            // Court pin: a Google Maps link or "lat, lng", parsed on the server.
            'map_pin' => ['nullable', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
                if (GoogleMaps::parsePin($value) !== null) {
                    return;
                }
                $fail(GoogleMaps::isShortLink($value) ? GoogleMaps::SHORT_LINK_ERROR : GoogleMaps::PIN_ERROR);
            }],
            // Pesos; fits the decimal(12, 2) column without rounding.
            'prize_pool' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'description' => ['nullable', 'string'],
            'start_date' => ['required', 'date'],
            'end_date' => [
                'required',
                'date',
                'after_or_equal:start_date',
            ],
        ];
    }

    /**
     * Age category/range and rules from validated input. Like the venue, a
     * field the form did not send is left untouched; a blank one clears it.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function eligibilityAttributes(Request $request, array $validated): array
    {
        if (! Tournament::supportsEligibility()) {
            return [];
        }

        $attributes = [];

        foreach (['age_category', 'min_age', 'max_age', 'rules'] as $field) {
            if ($request->exists($field)) {
                $attributes[$field] = $validated[$field] ?? null;
            }
        }

        if (Bracket::supported() && Tournament::supportsFormats()) {
            foreach (['group_count', 'qualifiers_per_group'] as $field) {
                if ($request->exists($field)) {
                    $attributes[$field] = $validated[$field] ?? null;
                }
            }
        }

        if (Tournament::supportsEntryFee() && $request->exists('entry_fee')) {
            $attributes['entry_fee'] = $validated['entry_fee'] ?? 0;
        }

        return $attributes;
    }

    /**
     * venue_lat/venue_lng from a validated map pin (blank clears them).
     *
     * @return array{venue_lat: ?float, venue_lng: ?float}
     */
    private function venuePinAttributes(?string $pin): array
    {
        [$lat, $lng] = GoogleMaps::parsePin($pin) ?? [null, null];

        return ['venue_lat' => $lat, 'venue_lng' => $lng];
    }

    /**
     * Tournament columns (excluding venue, prize pool and formats) from validated input.
     *
     * Status is never taken from the request: the model derives it from
     * the start and end dates when the tournament is saved.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function tournamentAttributes(array $validated): array
    {
        return [
            'name' => $validated['name'],
            'type' => $validated['type'],
            'description' => $validated['description'] ?? null,
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
        ];
    }
}
