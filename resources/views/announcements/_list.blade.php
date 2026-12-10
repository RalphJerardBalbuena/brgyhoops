{{--
    Read-only list of published announcements (public pages and manager
    dashboard). Expects: $announcements (iterable of Announcement).
    Title and message are escaped; only line breaks are preserved.
--}}
<div class="grid" style="gap: 16px;" data-announcement-list>
    @foreach ($announcements as $announcement)
        <article class="card card-ring" data-announcement="{{ $announcement->id }}">
            <div class="card-top">
                <div class="card-icon">
                    <i class="fa-solid fa-bullhorn" aria-hidden="true"></i>
                </div>
                <span class="card-subtitle">
                    {{ $announcement->tournament?->name ?? 'General announcement' }}
                    @if ($announcement->published_at)
                        &middot; {{ $announcement->published_at->timezone(config('app.tournament_timezone', 'Asia/Manila'))->format('M d, Y') }}
                    @endif
                </span>
            </div>

            <h3 class="card-title">{{ $announcement->title }}</h3>
            <div class="card-text">{!! nl2br(e($announcement->body)) !!}</div>
        </article>
    @endforeach
</div>
