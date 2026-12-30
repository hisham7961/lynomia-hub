{{-- فرزُ القوائم التي ليست جداول — نظيرُ cc/th بالمعاملات نفسِها: $cols = [col => label]، $default.
     يعكس الاتجاهَ على النشط، ويحفظ باقي المعاملات ويُسقط الترقيم. --}}
@php
    $sbCur = (string) request()->query('sort', $default ?? '');
    $sbDir = strtolower((string) request()->query('dir')) === 'asc' ? 'asc' : 'desc';
    $sbQ = collect(request()->query())->except(['sort', 'dir', 'page'])->filter(fn ($v) => ! is_array($v))->all();
@endphp
<nav class="se-sort" aria-label="الفرز">
    @foreach ($cols as $sbC => $sbL)
        @php $sbOn = $sbCur === $sbC; @endphp
        <a href="{{ request()->url() . '?' . http_build_query($sbQ + ['sort' => $sbC, 'dir' => ($sbOn && $sbDir === 'desc') ? 'asc' : 'desc']) }}"
           @if ($sbOn) aria-current="true" @endif>{{ $sbL }}@if ($sbOn)<span aria-hidden="true"> {{ $sbDir === 'asc' ? '↑' : '↓' }}</span><span class="vh"> {{ $sbDir === 'asc' ? 'تصاعدياً' : 'تنازلياً' }}</span>@endif</a>
    @endforeach
</nav>
