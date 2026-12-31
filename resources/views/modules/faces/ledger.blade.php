{{-- كشفٌ بالشهور: التاريخُ على الهامش، والمبلغُ في عموده، والمسدَّدُ يملأ خطَّ السطر --}}
@php $mon = null; @endphp
<div class="fc-ledger">
@foreach ($xs as $x)
    @php $d = $x->date('at'); $k = $d ? $F::month($d) . ' ' . $d->year : $x->nil('at', 'بلا تاريخ'); $amt = $x->num('amt'); $paid = $x->num('paid'); $pp = $amt && $paid !== null ? max(0, min(100, $paid / $amt * 100)) : null; $dl = $x->days('at'); @endphp
    @if ($k !== $mon)<div class="lg-mon"><b>{{ $k }}</b><small>{{ $x->label('at') }}</small></div>@php $mon = $k; @endphp@endif
    <article class="fx {{ 'h-' . $x->hue() }}">
        <time class="{{ $dl !== null && $dl < 0 && ! $x->done() ? 'late' : '' }}">@if ($d)<b>{{ $d->format('d') }}</b><small>{{ $F::weekday($d) }}</small>@else<b>—</b>@endif</time>
        <div class="lg-who"><h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->text('by') ?? $x->name() }}</a></h3>
            <p>@if ($x->text('by'))<bdi class="mono">{{ $x->name() }}</bdi>@endif @if ($x->text('kind'))<span>{{ $x->text('kind') }}</span>@endif @if ($x->text('ref'))<span>{{ $x->text('ref') }}</span>@endif</p></div>
        <div class="lg-st">@include('modules.faces._status')</div>
        <div class="lg-amt">@if ($amt !== null)<b>{{ $x->money() }}</b><small>{{ $x->cur() }}</small>@endif
            @if ($pp !== null)<span class="lg-paid" style="--p:{{ $pp }}%" role="img" aria-label="سُدّد {{ round($pp) }}٪"><i></i></span><small>{{ $pp >= 100 ? 'سُدّد كاملاً' : ($pp > 0 ? 'سُدّد ' . round($pp) . '٪' : 'لم يُسدَّد شيء') }}</small>@endif</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
