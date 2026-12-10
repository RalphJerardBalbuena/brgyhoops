@extends('layouts.app')

@section('title', 'Announcements')

@section('content')
    <x-page-header
        kicker="Tournament Administration"
        icon="fa-bullhorn"
        title="Manage"
        highlight="Announcements"
        description="Drafts are visible only to administrators. Published announcements appear on the public site and to team managers."
    >
        <a href="{{ route('admin.announcements.create') }}" class="button button-primary">
            <i class="fa-solid fa-plus" aria-hidden="true"></i>
            New announcement
        </a>
    </x-page-header>

    <div class="page-body">
        <div class="container">
            @include('partials.flash')

            @if ($announcements->isEmpty())
                <div class="empty-state">
                    <div class="empty-icon"><i class="fa-solid fa-bullhorn" aria-hidden="true"></i></div>
                    <h3>No announcements yet</h3>
                    <p>Create one to share updates with players, managers and the public.</p>
                </div>
            @else
                <div class="grid grid-2">
                    @foreach ($announcements as $announcement)
                        <article class="card" data-admin-announcement="{{ $announcement->id }}">
                            <div class="card-top" style="align-items: flex-start;">
                                <div>
                                    <h3 class="card-title">{{ $announcement->title }}</h3>
                                    <div class="card-subtitle">
                                        {{ $announcement->tournament?->name ?? 'General announcement' }}
                                    </div>
                                </div>
                                <span class="badge badge-{{ $announcement->isPublished() ? 'approved' : 'pending' }}">
                                    {{ \App\Models\Announcement::STATUSES[$announcement->status] ?? ucfirst($announcement->status) }}
                                </span>
                            </div>

                            <p class="card-text">{{ \Illuminate\Support\Str::limit($announcement->body, 180) }}</p>

                            <p class="card-text muted" style="margin-top: 8px;">
                                @if ($announcement->published_at)
                                    Published {{ $announcement->published_at->timezone(config('app.tournament_timezone', 'Asia/Manila'))->format('M d, Y h:i A') }}
                                @else
                                    Last edited {{ $announcement->updated_at?->timezone(config('app.tournament_timezone', 'Asia/Manila'))->format('M d, Y h:i A') }}
                                @endif
                            </p>

                            <div class="card-footer">
                                <a href="{{ route('admin.announcements.edit', $announcement) }}" class="button button-light button-sm">
                                    <i class="fa-solid fa-pen" aria-hidden="true"></i>
                                    Edit
                                </a>

                                <form method="POST" action="{{ route('admin.announcements.destroy', $announcement) }}" class="inline-form"
                                      data-confirm="Delete “{{ $announcement->title }}”? This cannot be undone."
                                      data-confirm-title="Delete announcement?"
                                      data-confirm-action="Delete"
                                      data-confirm-variant="danger">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="button button-danger button-sm" data-loading-text="Deleting…">
                                        <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                        Delete
                                    </button>
                                </form>
                            </div>
                        </article>
                    @endforeach
                </div>

                @include('announcements._pager', ['paginator' => $announcements])
            @endif
        </div>
    </div>
@endsection
