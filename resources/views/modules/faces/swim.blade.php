{{-- خطٌّ زمنيّ: كلُّ فترةٍ بطولها الحقيقيّ في حارة صاحبها، والخطُّ الرأسيّ اليوم --}}
@php $W = $F::window($xs); @endphp
<div class="fc-swim">
    @if ($W)<div class="sw-axis" aria-hidden="true">@foreach ($W['ticks'] as [$m, $p])<span style="--x:{{ $p }}%">{{ $F::month($m) }}@if ($m->month === 1 || $loop->first) {{ $m->year }}@endif</span>@endforeach</div>@endif
@foreach ($xs as $x)
    @php $a = $x->date('from'); $b = $x->date('to') ?? null; $p1 = $W && $a ? $W['pos']($a) : null; $p2 = $W ? $W['pos']($b ?? $a ?? now()) : null; $dl = $x->days('to'); @endphp
    <article class="fx {{ 'h-' . $x->hue() }}">
        <header><h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->text('who') && $module === 'leaves' ? $x->text('who') : $x->name() }}</a></h3>
            <p>{{ implode(' · ', array_filter([$x->text('kind'), $x->text('ref'), $module === 'leaves' ? null : $x->text('who')])) }}</p></header>
        <div class="sw-lane">
            @if ($W && $W['now'] !== null)<em class="sw-now" style="--x:{{ $W['now'] }}%"></em>@endif
            @if ($p1 !== null)<a class="sw-bar {{ $b ? '' : 'open' }} {{ $b && $p2 - $p1 < 16 ? 'thin' : '' }}" hx-boost="false" href="{{ $x->url() }}" tabindex="-1" style="--a:{{ $p1 }}%;--w:{{ max(1.6, ($b ? $p2 : 100) - $p1) }}%"><b>{{ $x->text('n') !== null ? $x->text('n') . ' يوم' : ($a && $b ? (int) $a->diffInDays($b) + 1 . ' يوم' : $x->nil('to', 'مفتوح')) }}</b></a>
            @else<span class="sw-none">{{ $x->nil('from', 'بلا تاريخ بداية') }}</span>@endif
        </div>
        <div class="sw-end"><time>من <bdi>{{ $x->text('from') ?? $x->nil('from', '—') }}</bdi><br>إلى <bdi>{{ $x->text('to') ?? $x->nil('to', 'مفتوح') }}</bdi></time>@include('modules.faces._status')</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
