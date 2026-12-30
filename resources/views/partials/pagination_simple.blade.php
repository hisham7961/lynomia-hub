{{-- ترقيم بلا عدّ إجمالي — للجداول سريعة النمو حيث COUNT(*) نفسه هو العبء --}}
@if ($paginator->hasPages())
    <nav class="pager" aria-label="التنقل بين الصفحات">
        @if ($paginator->onFirstPage())<span class="pg dis" aria-disabled="true">السابق</span>@else<a class="pg" rel="prev" href="{{ $paginator->previousPageUrl() }}">السابق</a>@endif
        <span class="pg info">صفحة {{ $paginator->currentPage() }}</span>
        @if ($paginator->hasMorePages())<a class="pg" rel="next" href="{{ $paginator->nextPageUrl() }}">التالي</a>@else<span class="pg dis" aria-disabled="true">التالي</span>@endif
    </nav>
@endif
