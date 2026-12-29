<div class="fc-art {{ $module }}">
@foreach ($xs as $x)
    @php $dl = $x->days('to'); @endphp
    <article class="fx {{ 'h-' . ($x->text('kind') ? $x->tone('kind') : $F::hue($x->name())) }}">
        <a class="ar-pic" hx-boost="false" href="{{ $x->url() }}">@if ($x->raw('pic'))<img loading="lazy" src="{{ route('file.show', $x->raw('pic')) }}" alt="">@else<i aria-hidden="true">{{ $x->initials() }}</i>@endif @if ($x->text('ver'))<bdi class="mono">{{ $x->text('ver') }}</bdi>@endif</a>
        <h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
        <p>{{ implode(' · ', array_filter([$x->text('kind'), $x->text('ref'), $x->text('who')])) }}</p>
        @if ($x->text('n') !== null || $x->text('mark') !== null)<div class="ar-num">@foreach (['n', 'mark'] as $r)@if ($x->text($r) !== null)<span><b>{{ $x->text($r) }}</b><small>{{ $x->label($r) }}</small></span>@endif @endforeach</div>@endif
        <div class="dl-tags">@include('modules.faces._status')@if ($dl !== null)<span class="fx-due {{ $dl < 0 && ! $x->done() ? 'late' : ($dl < 3 ? 'soon' : '') }}">{{ $x->label('to') }} <b>{{ $x->left('to') }}</b></span>@endif</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
