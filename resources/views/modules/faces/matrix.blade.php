{{-- المصفوفة: موضعُ السجل هو حكمُه. الخطر: احتمالٌ × شدة. الفكرة: أثرٌ × سهولة --}}
@php
    $num = $module === 'ideas'; $fy = collect($xs[0]->def['fields'])->firstWhere('key', $num ? 'impact' : 'likelihood'); $fx = collect($xs[0]->def['fields'])->firstWhere('key', $num ? 'ease' : 'severity');
    $Y = $num ? ['عالٍ', 'متوسط', 'منخفض'] : (array) ($fy['options'] ?? []); $X = $num ? ['صعبة', 'متوسطة', 'سهلة'] : array_reverse((array) ($fx['options'] ?? []));
    $bin = fn ($v) => $v === null ? null : ($v >= 7 ? 2 : ($v >= 4 ? 1 : 0)); $cell = []; $free = [];
    foreach ($xs as $i => $x) { $y = $num ? (($q = $bin($x->num('y'))) === null ? null : 2 - $q) : array_search($x->text('y'), $Y, true); $c = $num ? $bin($x->num('x')) : array_search($x->text('x'), $X, true);
        if ($y === null || $y === false || $c === null || $c === false) $free[] = $i + 1; else $cell[$y][$c][] = $i; }
    $ny = count($Y); $nx = count($X);
@endphp
<div class="fc-matrix {{ $num ? 'good' : '' }}">
    <figure style="--nx:{{ $nx }}">
        <figcaption><b>{{ $fy['label'] ?? '' }}</b> × <b>{{ $fx['label'] ?? '' }}</b>@if ($xs[0]->blind('x') || $xs[0]->blind('y'))<small>التقدير {{ \App\Support\Platform\Modules\FieldMask::TEXT }}</small>@elseif ($free)<small>بلا تقدير: {{ implode('، ', $free) }}</small>@endif</figcaption>
        <div class="mx-grid">
            @foreach ($Y as $yi => $yl)<span class="yl">{{ $yl }}</span>@foreach ($X as $xi => $xl)<div class="mx-c" style="--v:{{ round((($ny - 1 - $yi) + $xi) / max(1, $ny + $nx - 2) * 100) }}%">@foreach ($cell[$yi][$xi] ?? [] as $i)<a href="#mx{{ $i }}" hx-boost="false" title="{{ $xs[$i]->name() }}">{{ $i + 1 }}</a>@endforeach</div>@endforeach @endforeach
            <span></span>@foreach ($X as $xl)<span class="xl">{{ $xl }}</span>@endforeach
        </div>
    </figure>
    <div class="mx-list">
    @foreach ($xs as $i => $x)
        <article class="fx {{ 'h-' . $x->hue() }}" id="mx{{ $i }}">
            <b class="mx-n">{{ $i + 1 }}</b>
            <div><h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
            <p>{{ implode(' · ', array_filter([$x->text('kind'), $x->text('ref'), $x->text('who')])) }}</p>
            <div class="dl-tags">@unless ($x->blind('y'))<span>{{ $x->label('y') }}: {{ $x->text('y') ?? 'غير مقدَّر' }}</span>@endunless @unless ($x->blind('x'))<span>{{ $x->label('x') }}: {{ $x->text('x') ?? 'غير مقدَّر' }}</span>@endunless @if ($x->text('n'))<span>{{ $x->label('n') }}: {{ $x->text('n') }}</span>@endif @include('modules.faces._status')</div></div>
            @include('modules.faces._rest')@include('modules.faces._acts')
        </article>
    @endforeach
    </div>
</div>
