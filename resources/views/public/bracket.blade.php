@extends('layouts.app')

@section('title', 'Bracket — ' . $tournament->name)

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/brgyhoops-bracket.css') }}">
@endpush

@section('content')
    <x-page-header
        kicker="Tournament Bracket"
        icon="fa-sitemap"
        :title="$tournament->name"
        highlight="Bracket"
        :description="$tournament->tournamentFormatLabel() ?? 'Basketball tournament'"
    >
        <a href="{{ route('public.tournament', $tournament) }}" class="button button-outline">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
            Tournament page
        </a>
    </x-page-header>

    <div class="page-body">
        <div class="container">
            @if ($bracket)
                @include('brackets._board', ['bracket' => $bracket, 'reveal' => false])
            @else
                <div class="empty-state">
                    <div class="empty-icon"><i class="fa-solid fa-sitemap" aria-hidden="true"></i></div>
                    <h3>The bracket has not been drawn yet</h3>
                    <p>Check back once the organizers publish the matchups.</p>
                </div>
            @endif
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/brgyhoops-bracket.js') }}" defer></script>
@endpush
