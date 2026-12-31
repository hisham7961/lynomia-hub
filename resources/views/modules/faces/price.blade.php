{{-- أعمدةُ الأسعار كما يراها العميل --}}
<div class="fc-price">
@foreach ($xs as $x)
    @php $was = $x->num('was'); $now = $x->num('amt'); $feat = array_slice(array_values(array_filter(array_map('trim', preg_split('/[\n،]+/u', (string) $x->text('text'))))), 0, 5); @endphp
    <article class="fx {{ 'h-' . $F::hue($x->text('ref')) }} {{ $x->off() ? 'dim' : '' }}">
        <small class="pc-of">{{ $x->text('ref') ?? '—' }}</small>
        <h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
        <div class="pc-amt">@if ($now !== null)<b>{{ $x->money() }}</b><span>{{ $x->cur() }}<small>{{ $x->text('cycle') }}</small></span>@else<b class="t">{{ $x->nil('amt', 'بلا سعر') }}</b>@endif</div>
        @if ($was !== null && $now !== null && $was != $now)<p class="pc-was">كان <s>{{ number_format($was) }}</s> {{ $now > $was ? 'وارتفع' : 'وانخفض' }} {{ $was ? round(abs($now - $was) / $was * 100) . '٪' : '' }}</p>@endif
        @if ($feat)<ul>@foreach ($feat as $l)<li>{{ $l }}</li>@endforeach</ul>@endif
        <div class="dl-tags">@if ($x->text('kind'))<span>{{ $x->text('kind') }}</span>@endif @if ($x->text('who'))<span>{{ $x->text('who') }}</span>@endif @if ($x->text('at'))<span>{{ $x->label('at') }} {{ $x->text('at') }}</span>@endif @include('modules.faces._status')</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
