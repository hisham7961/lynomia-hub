{{-- يومُ الدوام: من السادسة إلى منتصف الليل، والشريطُ من الدخول إلى الخروج --}}
@php $hm = function ($t) { return $t && preg_match('/^(\d{1,2}):(\d{2})/', (string) $t, $m) ? $m[1] + $m[2] / 60 : null; }; $px = fn ($h) => round(max(0, min(100, ($h - 6) / 18 * 100)), 1); $day = null; @endphp
<div class="fc-clock">
    <div class="ck-axis" aria-hidden="true">@foreach ([6, 9, 12, 15, 18, 21, 24] as $h)<span style="--x:{{ $px($h) }}%">{{ $h % 24 }}:00</span>@endforeach</div>
@foreach ($xs as $x)
    @php $d = $x->date('at'); $i = $hm($x->raw('in')); $o = $hm($x->raw('out')); $end = $o === null ? null : ($i !== null && $o < $i ? 24 : $o); $k = $x->text('at'); @endphp
    @if ($k !== $day)<h3 class="ck-day">{{ $d ? $F::weekday($d) . ' ' . $d->format('d') . ' ' . $F::month($d) : $x->nil('at', 'بلا تاريخ') }}</h3>@php $day = $k; @endphp@endif
    <article class="fx {{ 'h-' . $x->hue() }}">
        <header><i aria-hidden="true">{{ $x->initials($x->text('who')) }}</i><h4><a hx-boost="false" href="{{ $x->url() }}">{{ $x->text('who') ?? $x->name() }}</a></h4></header>
        <div class="ck-lane">@if ($i !== null)<span class="{{ $end === null ? 'open' : '' }}" style="--a:{{ $px($i) }}%;--w:{{ $end === null ? 6 : max(2, $px($end) - $px($i)) }}%"><b>{{ $x->text('in') }}</b><b>{{ $x->text('out') ?? $x->nil('out', 'لم يخرج') }}</b></span>@else<small>{{ $x->nil('in', 'لا دخول مسجَّل') }}</small>@endif</div>
        <div class="ck-end">@if ($x->text('n') !== null)<b>{{ $x->text('n') }} <small>ساعة</small></b>@endif @include('modules.faces._status')</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
