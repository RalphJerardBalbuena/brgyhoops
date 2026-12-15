@extends('layouts.app')

@section('title', 'Tournament Standings')

@php
    $isAdmin = auth()->user()->role === 'admin';
    $canAdjust = $isAdmin && ($adjustmentsSupported ?? false);
    $allAdjustments = collect($standings)->flatMap(fn ($row) => $row['adjustments'])->sortByDesc('id');
@endphp

@section('content')
    <x-page-header
        kicker="Standings & Results"
        icon="fa-ranking-star"
        title="Tournament"
        highlight="Standings"
        description="Rankings are based on completed games: 2 points for a win, 1 point for a loss. Live games count once marked final."
    >
        <x-slot:meta>
            <x-tournament-context :tournament="$activeTournament" />
        </x-slot:meta>
    </x-page-header>

    <div class="page-body">
        <div class="container">
            @include('partials.flash')

            <div class="button-row" style="margin-bottom: 24px;">
                @if (auth()->user()->role === 'admin')
                    <a href="{{ route('admin.dashboard') }}" class="button button-light button-sm">
                        <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                        Back to Dashboard
                    </a>
                    <a href="{{ route('tournaments.index') }}" class="button button-light button-sm">
                        <i class="fa-solid fa-arrow-right-arrow-left" aria-hidden="true"></i>
                        Change Tournament
                    </a>
                    <a href="{{ route('games.index') }}" class="button button-light button-sm">
                        <i class="fa-solid fa-calendar-days" aria-hidden="true"></i>
                        Game Schedule
                    </a>
                @else
                    <a href="{{ route('manager.dashboard') }}" class="button button-light button-sm">
                        <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                        Back to Dashboard
                    </a>
                    <a href="{{ route('tournaments.index') }}" class="button button-light button-sm">
                        <i class="fa-solid fa-arrow-right-arrow-left" aria-hidden="true"></i>
                        Change Tournament
                    </a>
                    <a href="{{ route('games.index') }}" class="button button-light button-sm">
                        <i class="fa-solid fa-calendar-days" aria-hidden="true"></i>
                        Game Schedule
                    </a>
                    <a href="{{ route('teams.index') }}" class="button button-light button-sm">
                        <i class="fa-solid fa-people-group" aria-hidden="true"></i>
                        Manage Teams
                    </a>
                @endif
            </div>

            @if (empty($standings))
                <div class="empty-state">
                    <div class="empty-icon">
                        <i class="fa-solid fa-ranking-star" aria-hidden="true"></i>
                    </div>
                    <h3>No standings yet</h3>
                    <p>No teams are registered in this tournament yet.</p>
                </div>
            @else
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th class="num">Rank</th>
                                <th>Team</th>
                                <th class="num">Played</th>
                                <th class="num">Wins</th>
                                <th class="num">Losses</th>
                                <th class="num">Points</th>
                            </tr>
                        </thead>

                        <tbody>
                            @foreach ($standings as $index => $standing)
                                <tr id="team-{{ $standing['team']->id }}" @if ($standing['adjusted']) data-adjusted @endif>
                                    <td class="num">
                                        <span class="rank">{{ $index + 1 }}</span>
                                    </td>

                                    <td class="team-name">
                                        {{ $standing['team']->name }}

                                        @if ($standing['adjusted'])
                                            <span class="badge badge-pending" title="{{ $standing['adjustments']->map(fn ($a) => $a->summary().': '.$a->reason)->implode(' | ') }}">Adjusted</span>
                                        @endif

                                        @if ($standing['team']->isEliminated())
                                            <span class="badge badge-cancelled">Eliminated</span>
                                        @elseif (auth()->user()->role === 'admin'
                                            && $activeTournament->status === 'ongoing'
                                            && $standing['team']->application_status === 'approved')
                                            <form method="POST"
                                                  action="{{ route('standings.teams.eliminate', $standing['team']) }}"
                                                  class="inline-form"
                                                  data-confirm="Mark {{ $standing['team']->name }} as officially eliminated? This cannot be undone here."
                                                  data-confirm-title="Eliminate this team?"
                                                  data-confirm-action="Mark eliminated"
                                                  data-confirm-variant="danger">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit" class="button button-light button-sm" data-loading-text="Saving…">
                                                    Mark eliminated
                                                </button>
                                            </form>
                                        @endif
                                    </td>

                                    <td class="num">
                                        {{ $standing['played'] }}
                                    </td>

                                    <td class="num">
                                        {{ $standing['wins'] }}
                                    </td>

                                    <td class="num">
                                        {{ $standing['losses'] }}
                                    </td>

                                    <td class="num">
                                        <span class="points">{{ $standing['points'] }}</span>
                                    </td>
                                </tr>

                                @if ($canAdjust)
                                    @php
                                        $bag = $errors->getBag('adjust_'.$standing['team']->id);
                                    @endphp
                                    <tr class="adjust-row">
                                        <td></td>
                                        <td colspan="5">
                                            <details class="adjust-details" @if ($bag->any()) open @endif>
                                                <summary>Adjust standings for {{ $standing['team']->name }}</summary>
                                                <form method="POST" action="{{ route('standings.teams.adjust', $standing['team']) }}" class="adjust-form" data-adjust-form>
                                                    @csrf
                                                    <label>Wins ±<input type="number" name="wins" min="-50" max="50" value="{{ $bag->any() ? old('wins') : '' }}" placeholder="0"></label>
                                                    <label>Losses ±<input type="number" name="losses" min="-50" max="50" value="{{ $bag->any() ? old('losses') : '' }}" placeholder="0"></label>
                                                    <label>Points ±<input type="number" name="points" min="-100" max="100" value="{{ $bag->any() ? old('points') : '' }}" placeholder="0"></label>
                                                    <label class="adjust-reason">Reason *<input type="text" name="reason" maxlength="500" required value="{{ $bag->any() ? old('reason') : '' }}" placeholder="e.g. Forfeit: Team X fielded an ineligible player"></label>
                                                    <button type="submit" class="button button-dark button-sm" data-loading-text="Saving…">Save adjustment</button>
                                                </form>
                                                @if ($bag->any())
                                                    <div class="field-error">{{ $bag->first() }}</div>
                                                @endif
                                                <p class="field-hint">Use negative numbers to take away. Each adjustment is logged with your name and the reason.</p>
                                            </details>
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($allAdjustments->isNotEmpty())
                    <section class="page-section" data-adjustment-log>
                        <h2>Standing adjustments</h2>
                        <div class="table-wrap">
                            <table class="table">
                                <thead>
                                    <tr><th>When</th><th>Team</th><th>Change</th><th>Reason</th><th>By</th></tr>
                                </thead>
                                <tbody>
                                    @foreach ($allAdjustments as $adjustment)
                                        <tr>
                                            <td>{{ $adjustment->created_at?->timezone('Asia/Manila')->format('M d, Y h:i A') }}</td>
                                            <td class="team-name">{{ $adjustment->team?->name }}</td>
                                            <td>{{ $adjustment->summary() }}</td>
                                            <td>{{ $adjustment->reason }}</td>
                                            <td>{{ $adjustment->user?->name ?? 'Deleted user' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </section>
                @endif
            @endif
        </div>
    </div>
@endsection
