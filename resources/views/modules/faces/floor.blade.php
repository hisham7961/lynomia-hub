{{-- المخطط: مبنى، ثم مناطقُه غرفٌ، ثم المكاتبُ في مواضعها --}}
@php $gs = []; foreach ($xs as $x) $gs[$x->text('grp') ?? $x->nil('grp', 'بلا مبنى')][$x->text('zone') ?? $x->nil('zone', 'بلا منطقة')][] = $x; @endphp
<div class="fc-floor">
@foreach ($gs as $g => $zones)
    <section><h3>{{ $g }}</h3><div class="fl-plan">
    @foreach ($zones as $z => $list)
        <div class="fl-room"><b>{{ $z }}</b><div>
        @foreach ($list as $x)
            <article class="fx {{ 'h-' . $x->hue() }} {{ $x->text('who') ? 'busy' : '' }}">
                <a hx-boost="false" href="{{ $x->url() }}" class="fl-desk"><i aria-hidden="true">{{ $x->text('who') ? $x->initials($x->text('who')) : '' }}</i><b class="ltr">{{ $x->name() }}</b><small>{{ $x->text('who') ?? $x->nil('who', 'شاغر') }}</small></a>
                <p>{{ implode(' · ', array_filter([$x->text('kind'), $x->text('desk') ? 'مكتب ' . $x->text('desk') : null, $x->text('sub')])) }}</p>
                @include('modules.faces._status')@include('modules.faces._rest')@include('modules.faces._acts')
            </article>
        @endforeach
        </div></div>
    @endforeach
    </div></section>
@endforeach
</div>
