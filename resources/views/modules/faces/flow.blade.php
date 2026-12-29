{{-- وصلة: من طرفٍ إلى طرف، وما يعبر بينهما على السلك --}}
<div class="fc-flow">
@foreach ($xs as $x)
    @php $crit = $x->text('mark'); $hot = in_array($crit, ['حرجة', 'عالية'], true); @endphp
    <article class="fx {{ 'h-' . ($hot ? 'coral' : $x->hue()) }}">
        <h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->text('item') ?? $x->name() }}</a>@if ($x->text('item'))<small class="mono">{{ $x->name() }}</small>@endif</h3>
        <div class="fw-run">
            <span class="fw-end"><small>{{ $x->label('a') }}</small>{{ $x->text('a') ?? 'خارج النظام' }}</span>
            <span class="fw-wire"><i aria-hidden="true"></i><b>{{ $x->text('n') ?? $x->text('kind') ?? '' }}</b></span>
            <span class="fw-end b"><small>{{ $x->label('b') }}</small>{{ $x->text('b') ?? 'خارج النظام' }}</span>
        </div>
        <div class="dl-tags">@if ($x->text('n') !== null && $x->text('kind'))<span>{{ $x->text('kind') }}</span>@endif @if ($crit)<span>{{ $x->label('mark') }}: {{ $crit }}</span>@endif @if ($x->text('at'))<span>{{ $x->text('at') }}</span>@endif @include('modules.faces._status')</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
