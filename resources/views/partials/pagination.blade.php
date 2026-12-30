@if ($paginator->hasPages())
@php
    $cur = $paginator->currentPage(); $last = $paginator->lastPage();
    $from = max(1, $cur - 2); $to = min($last, $cur + 2);
@endphp
<nav class="pager" aria-label="ترقيم الصفحات">
    @if ($paginator->onFirstPage())<span class="pg dis" aria-disabled="true">السابق</span>@else<a class="pg" rel="prev" href="{{ $paginator->previousPageUrl() }}">السابق</a>@endif
    @if ($from > 1)<a class="pg" href="{{ $paginator->url(1) }}">1</a>@if ($from > 2)<span class="pg dis">…</span>@endif @endif
    @for ($i = $from; $i <= $to; $i++)
        <a class="pg {{ $i === $cur ? 'cur' : '' }}" @if ($i === $cur) aria-current="page" @endif href="{{ $paginator->url($i) }}">{{ $i }}</a>
    @endfor
    @if ($to < $last)@if ($to < $last - 1)<span class="pg dis">…</span>@endif<a class="pg" href="{{ $paginator->url($last) }}">{{ $last }}</a>@endif
    @if ($paginator->hasMorePages())<a class="pg" rel="next" href="{{ $paginator->nextPageUrl() }}">التالي</a>@else<span class="pg dis" aria-disabled="true">التالي</span>@endif
    <span class="pg info">{{ number_format($paginator->total()) }} سجلاً</span>
</nav>
@endif
