{{-- مدى الانتهاء: محورٌ واحد من اليوم إلى سنة، وكلُّ سجلٍّ يقف عند يومه --}}
<div class="fc-runway">
    <div class="rw-axis" aria-hidden="true"><span style="--x:0">اليوم</span><span style="--x:25">٣ أشهر</span><span style="--x:50">٦ أشهر</span><span style="--x:75">٩ أشهر</span><span style="--x:100">سنة</span></div>
@foreach (collect($xs)->sortBy(fn ($x) => $x->raw('to', false) ?? '9999') as $x)
    @php $rw = $ruled[$x->row->id] ?? null; $dl = $rw ? $rw['days'] : $x->days('to'); $p = $dl === null ? 0 : max(0, min(100, $dl / 365 * 100)); $z = $dl === null ? 'none' : ($dl < 0 ? 'late' : ($dl < 30 ? 'hot' : ($dl < 90 ? 'soon' : 'safe'))); $z = $rw['zone'] ?? $z; @endphp
    <article class="fx {{ $z }}">
        <header><h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
            <p>{{ implode(' · ', array_filter([$x->text('by'), $x->text('ref'), $x->text('who')])) ?: '—' }}</p></header>
        <div class="rw-lane" style="--p:{{ $p }}%"><i></i><b>{{ $dl === null ? ($rw ? $rw['label'] : $x->nil('to', 'بلا تاريخ')) : ($dl < 0 ? 'انتهى منذ ' . -$dl . ' يوم' : ($dl === 0 ? 'اليوم' : $dl . ' يوم')) }}</b></div>
        <div class="rw-end">@if ($x->text('to'))<time>{{ $x->text('to') }}</time>@endif
            @if (($m = $x->money()) !== null)<b>{{ $m }} <small>{{ $x->cur() }}</small></b>@endif
            @if ($x->raw('auto') !== null)<small class="rw-auto">{{ $x->raw('auto') ? 'يتجدد تلقائياً' : 'تجديد يدوي' }}</small>@endif
            @include('modules.faces._status')</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
