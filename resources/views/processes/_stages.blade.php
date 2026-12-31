{{-- مراحلُ عملية: الشريطُ كم بقي نصفُ ما خرج منها، والعلامةُ مهلتُها. يتوقع $stages من `FlowBook::one` --}}
@php
    use App\Support\Insights\Strategy\Flow\Stays;
    use App\Support\Platform\Counted;
    $top = max([1, ...array_map(fn (array $s) => max((int) $s['median'], (int) $s['limit'] * 86400), array_values($stages))]);
    $over = fn (array $s) => $s['limit'] !== null && $s['median'] > $s['limit'] * 86400;
@endphp
<ol class="sl-bars one">@foreach ($stages as $s)
    <li class="{{ $s['median'] === null ? 'none' : ($over($s) ? 'dn' : 'up') }}">
        <div class="who"><b>{{ $s['name'] }}</b><small>{{ $s['said'] }}</small></div>
        <div class="track" aria-hidden="true">@if ($s['median'] !== null)<i style="--w:{{ intdiv($s['median'] * 100, $top) }}%"></i>@endif @if ($s['limit'])<s style="--w:{{ min(99, intdiv($s['limit'] * 8640000, $top)) }}%"></s>@endif</div>
        <div class="val">@if ($s['median'] !== null)<bdi>{{ Stays::said($s['median']) }}</bdi><small>وسيطُ {{ Counted::of($s['count'], 'record') }}</small>@if ($s['was'] !== null)<small>كان {{ Stays::said($s['was']) }}</small>@endif
            @else<small>{{ $s['count'] ? 'خرج منها ' . Counted::of($s['count'], 'record') . ' فقط' : 'لم يخرج منها شيء' }}</small>@endif</div>
    </li>@endforeach</ol>
