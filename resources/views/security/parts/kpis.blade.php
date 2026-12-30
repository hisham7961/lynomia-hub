{{-- (WP-4.5 · §2.1) كلُّ رقمٍ من مصدره الواحد في المتحكّم ($cards) وخلفه بابُ مركزه — فهرسُ أبوابٍ لا رفُّ أرقام --}}
<nav class="se-doors" aria-label="لوحة القيادة: مراكز الأمان">
    @foreach ($cards as $c)
        @php $tag = empty($c['url']) ? 'span' : 'a'; @endphp
        <{{ $tag }} @if ($tag === 'a') href="{{ $c['url'] }}" @endif class="{{ $c['tone'] ?? '' }}" @if (! empty($c['hint'])) title="{{ $c['hint'] }}" @endif><b>{{ $c['value'] }}</b><span>{{ $c['label'] }}@if (! empty($c['sub']))<small>{{ $c['sub'] }}</small>@endif</span></{{ $tag }}>
    @endforeach
</nav>
