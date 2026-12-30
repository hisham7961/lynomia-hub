{{-- أجندةٌ بالأيام: اليومُ رقمٌ كبيرٌ على العمود، وما وقع فيه بجانبه --}}
@php $days = []; foreach ($xs as $x) { $d = $x->date('at'); $days[$d ? $d->toDateString() : ''][] = [$x, $d]; } @endphp
<div class="fc-agenda">
@foreach ($days as $k => $list)
    @php $d = $list[0][1]; $dn = $d ? (int) now()->startOfDay()->diffInDays($d->copy()->startOfDay(), false) : null; @endphp
    <section class="{{ $dn === 0 ? 'today' : ($dn !== null && $dn > 0 ? 'next' : '') }}">
        <header>@if ($d)<b>{{ $d->format('d') }}</b><span>{{ $F::month($d) }}@if ($d->year !== now()->year) {{ $d->year }}@endif<small>{{ $dn === 0 ? 'اليوم' : ($dn === 1 ? 'غداً' : ($dn === -1 ? 'أمس' : $F::weekday($d))) }}</small></span>@else<b>؟</b><span>{{ $list[0][0]->nil('at', 'بلا تاريخ') }}</span>@endif</header>
        <div>
        @foreach ($list as [$x, $dd])
            <article class="fx {{ 'h-' . $x->hue() }}">
                <div class="ag-t">@if ($dd && $dd->format('H:i') !== '00:00')<time>{{ $dd->format('H:i') }}</time>@endif<i aria-hidden="true"></i></div>
                <div class="ag-b">
                    <h3><a hx-boost="false" href="{{ $x->url() }}">{{ \Illuminate\Support\Str::limit($x->name(), 120) }}</a></h3>
                    <p>@foreach (['kind', 'ref', 'who'] as $r)@if ($x->text($r))<span class="{{ $r }}">{{ $x->text($r) }}</span>@endif @endforeach @if ($x->text('to'))<span>{{ $x->label('to') }} {{ $x->text('to') }}</span>@endif</p>
                    @if ($x->text('text'))<blockquote>{{ \Illuminate\Support\Str::limit($x->text('text'), 150) }}</blockquote>@endif
                    @if (($pc = $x->num('pct')) !== null)<span class="ag-pct" style="--p:{{ min(100, $pc) }}%"><i></i><b>{{ round($pc) }}٪</b></span>@endif
                </div>
                <div class="ag-e">@if ($x->text('n') !== null)<span><b>{{ $x->text('n') }}</b><small>{{ $x->label('n') }}</small></span>@endif
                    @if (($m = $x->money()) !== null)<span><b>{{ $m }}</b><small>{{ $x->cur() }}</small></span>@endif @include('modules.faces._status')</div>
                @include('modules.faces._rest')@include('modules.faces._acts')
            </article>
        @endforeach
        </div>
    </section>
@endforeach
</div>
