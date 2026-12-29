{{-- لوحةُ المفاتيح: كلُّ حسابٍ مفتاحٌ معلَّق، وحلقتُه تُغلق حين تُفعَّل المصادقة الثنائية --}}
<div class="fc-key">
@foreach ($xs as $x)
    @php $two = $module === 'vault' ? null : (bool) $x->raw('two'); $dl = $x->days('to'); @endphp
    <article class="fx {{ 'h-' . ($two === false ? 'amber' : $F::hue($x->text('kind') ?? $x->name())) }}">
        <span class="ky-ring {{ $two === false ? 'open' : '' }}" aria-hidden="true"><i></i></span>
        <div class="ky-id"><h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
            <p>@if ($x->text('sub'))<bdi>{{ $x->text('sub') }}</bdi>@endif @if ($x->text('ref'))<span>{{ $x->text('ref') }}</span>@endif</p></div>
        <div class="dl-tags">@if ($x->text('kind'))<span>{{ $x->text('kind') }}</span>@endif
            @if ($two !== null && $x->label('two'))<span class="{{ $two ? 'safe' : 'hot' }}">{{ $two ? 'مصادقة ثنائية' : 'بلا مصادقة ثنائية' }}</span>@endif @include('modules.faces._status')
            @if ($dl !== null)<span class="fx-due {{ $dl < 0 ? 'late' : ($dl < 45 ? 'soon' : '') }}">{{ $x->label('to') }} <b>{{ $x->left('to') }}</b></span>@endif</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
