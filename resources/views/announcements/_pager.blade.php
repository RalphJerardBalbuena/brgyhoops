{{-- Previous/next links for a simple paginator, in the app's button style. --}}
@if ($paginator->hasPages())
    <nav class="button-row" style="margin-top: 22px; justify-content: center;" aria-label="Announcement pages">
        @if ($paginator->previousPageUrl())
            <a href="{{ $paginator->previousPageUrl() }}" class="button button-light button-sm" rel="prev">
                <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                Newer
            </a>
        @endif

        @if ($paginator->nextPageUrl())
            <a href="{{ $paginator->nextPageUrl() }}" class="button button-light button-sm" rel="next">
                Older
                <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </a>
        @endif
    </nav>
@endif
