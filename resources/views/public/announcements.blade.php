@extends('layouts.app')

@section('title', 'Announcements')

@section('content')
    <x-page-header
        kicker="Alangalang Leyte Basketball Tournaments"
        icon="fa-bullhorn"
        title="Tournament"
        highlight="Announcements"
        :description="$tournament ? 'Updates for ' . $tournament->name . ' and general announcements.' : 'Updates from the tournament organizers.'"
    >
        <a href="{{ $tournament ? route('public.tournament', $tournament) : route('public.dashboard') }}" class="button button-outline">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
            {{ $tournament ? 'Tournament page' : 'Tournaments' }}
        </a>
    </x-page-header>

    <div class="page-body">
        <div class="container-narrow">
            @if ($announcements->isEmpty())
                <div class="empty-state">
                    <div class="empty-icon"><i class="fa-solid fa-bullhorn" aria-hidden="true"></i></div>
                    <h3>No announcements yet</h3>
                    <p>Tournament announcements and important updates will appear here.</p>
                </div>
            @else
                @include('announcements._list', ['announcements' => $announcements])
                @include('announcements._pager', ['paginator' => $announcements])
            @endif
        </div>
    </div>
@endsection
