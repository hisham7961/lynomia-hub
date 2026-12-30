<div class="fc-bank">
@foreach ($xs as $x)
    @php $v = $x->num('amt'); $min = $x->num('min'); $low = $v !== null && $min !== null && $v < $min; @endphp
    <article class="fx {{ 'h-' . (['صندوق نقدي' => 'teal', 'محفظة إلكترونية' => 'violet', 'بطاقة' => 'orchid'][$x->text('kind')] ?? 'azure') }}">
        <a class="bn-card" hx-boost="false" href="{{ $x->url() }}">
            <span><small>{{ $x->text('kind') ?? '' }}</small><small>{{ $x->text('by') ?? '' }}</small></span>
            <i class="bn-chip" aria-hidden="true"></i>
            <b class="bn-amt">{{ $x->money() ?? '•••' }} <small>{{ $v === null ? '' : $x->cur() }}</small></b>
            <span><strong>{{ $x->name() }}</strong>@if ($x->status())<small>{{ $x->status() }}</small>@endif</span>
        </a>
        @if ($min !== null && $v !== null)<div class="fx-due {{ $low ? 'late' : '' }}">{{ $low ? 'دون الحد الأدنى' : 'فوق الحد الأدنى' }} <b>{{ number_format(abs($v - $min)) }} {{ $x->cur() }}</b></div>@endif
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
