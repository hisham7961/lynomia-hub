{{-- رسمُ المدى: $points بترتيب الزمن (label, actual, expected, low, high, line)، و$say جملتُه لقارئ الشاشة، و$line اسمُ ما يُقاس عليه --}}
@php $g = \App\Support\Insights\Planning\RangeChart::of($points); @endphp
@if ($g)
<figure class="olk-fig" role="img" aria-label="{{ $say }}">
    <div class="olk-y" aria-hidden="true">@foreach ($g['ticks'] as $t)<span style="--y:{{ $t['y'] }}%"><bdi dir="ltr">{{ $t['text'] }}</bdi></span>@endforeach</div>
    <svg viewBox="0 0 {{ \App\Support\Insights\Planning\RangeChart::W }} {{ \App\Support\Insights\Planning\RangeChart::H }}" preserveAspectRatio="none" aria-hidden="true">
        @foreach ($g['ticks'] as $t)<line class="g" x1="0" x2="{{ \App\Support\Insights\Planning\RangeChart::W }}" y1="{{ $t['y'] * 3 }}" y2="{{ $t['y'] * 3 }}"/>@endforeach
        @if ($g['range'])<polygon class="r" points="{{ $g['range'] }}"/>@endif
        @if ($g['zero'] !== null)<line class="z" x1="0" x2="{{ \App\Support\Insights\Planning\RangeChart::W }}" y1="{{ $g['zero'] }}" y2="{{ $g['zero'] }}"/>@endif
        @foreach ($g['line'] as $d)<polyline class="t" points="{{ $d }}"/>@endforeach
        @foreach ($g['expected'] as $d)<polyline class="e" points="{{ $d }}"/>@endforeach
        @foreach ($g['actual'] as $d)<polyline class="a" points="{{ $d }}"/>@endforeach
    </svg>
    <div class="olk-x" aria-hidden="true">@foreach ($g['labels'] as $l)<span style="--x:{{ $l['x'] }}%"><bdi dir="ltr">{{ $l['text'] }}</bdi></span>@endforeach</div>
</figure>
<p class="dfr-key olk-key"><span><i class="a"></i> {{ $done }}</span><span><i class="e"></i> {{ $ahead }}</span>@if ($g['range'])<span><i class="r"></i> {{ $range }}</span>@endif{{ '' }}@if ($g['line'])<span><i class="t"></i> {{ $line }}</span>@endif</p>
@endif
