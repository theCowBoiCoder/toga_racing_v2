@if($paginator->hasPages())
    <nav class="team-actions" aria-label="Pages">
        @if(!$paginator->onFirstPage())<a class="button ghost" rel="prev" href="{{ $paginator->previousPageUrl() }}">← Newer</a>@endif
        @if($paginator->hasMorePages())<a class="button ghost" rel="next" href="{{ $paginator->nextPageUrl() }}">Older →</a>@endif
    </nav>
@endif
