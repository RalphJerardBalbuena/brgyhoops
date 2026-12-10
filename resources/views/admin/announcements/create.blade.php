@extends('layouts.app')

@section('title', 'New Announcement')

@section('content')
    <x-page-header
        kicker="Announcements"
        icon="fa-bullhorn"
        title="New"
        highlight="Announcement"
        description="Post an update for players, team managers and the public."
    >
        <a href="{{ route('admin.announcements.index') }}" class="button button-outline">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
            Back to announcements
        </a>
    </x-page-header>

    <div class="page-body">
        <div class="container-narrow">
            @include('partials.flash')

            <form method="POST" action="{{ route('admin.announcements.store') }}" class="card form-card">
                @csrf

                @include('admin.announcements._form', ['announcement' => null])

                <div class="form-actions">
                    <a href="{{ route('admin.announcements.index') }}" class="button button-light">Cancel</a>
                    <button type="submit" class="button button-primary" data-loading-text="Saving…">
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                        Save announcement
                    </button>
                </div>
            </form>
        </div>
    </div>
@endsection
