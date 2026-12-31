<div class="fc-sim">
@foreach ($xs as $x)
    <article class="fx {{ 'h-' . $F::hue($x->text('by') ?? $x->text('kind')) }}">
        <a class="sm-card" hx-boost="false" href="{{ $x->url() }}"><span><small>{{ $x->text('by') ?? $x->text('kind') ?? '' }}</small><i class="bn-chip" aria-hidden="true"></i></span>
            <b class="ltr">{{ $x->name() }}</b><small>{{ implode(' · ', array_filter([$x->text('by') ? $x->text('kind') : null, $x->text('place')])) }}</small></a>
        <p>{{ $x->text('sub') ?? $x->nil('sub', 'بلا استخدام مسجَّل') }}</p>
        <div class="dl-tags">@if ($x->text('who'))<span>{{ $x->text('who') }}</span>@endif @if ($x->raw('wa'))<span>واتساب</span>@endif @include('modules.faces._status')</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
