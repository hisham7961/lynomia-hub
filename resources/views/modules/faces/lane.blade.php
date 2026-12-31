{{-- المضمار: كلُّ عميلٍ (أو مرشّحٍ) في حارته، وموضعُه هو مرحلتُه الحالية --}}
@php $steps = $xs[0]->stages(); $bad = array_values(array_filter($steps, fn ($s) => hub_tone($s) === 'bad')); $run = array_values(array_diff($steps, $bad)); $n = max(1, count($run) - 1); @endphp
<div class="fc-lane" style="--n:{{ $n }}">
    <div class="ln-head" aria-hidden="true">@foreach ($run as $i => $s)<span style="--i:{{ $i }}">{{ $s }}</span>@endforeach</div>
@foreach ($xs as $x)
    @php $at = array_search($x->status(), $run, true); $out = $at === false && $x->status(); $dl = $x->days('next'); @endphp
    <article class="fx {{ 'h-' . $x->hue() }} {{ $out ? 'out' : '' }}">
        <header><h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a>@if ($x->raw('star'))<span class="ln-vip">VIP</span>@endif</h3>
            <p>{{ implode(' · ', array_filter([$x->text('sub'), $x->text('who')])) ?: '—' }}</p></header>
        <div class="ln-track" role="img" aria-label="{{ $x->status() ?: $x->nil('status', 'بلا مرحلة') }}">
            <span class="ln-rail">@foreach ($run as $i => $s)<i class="{{ $at !== false && $i <= $at ? 'on' : '' }}"></i>@endforeach</span>
            @if ($at !== false)<span class="ln-run" style="--i:{{ $at }}"><b>{{ $x->initials() }}</b></span>@else<span class="ln-off">{{ $x->status() ?: $x->nil('status', 'بلا مرحلة') }}</span>@endif
        </div>
        <div class="ln-end">
            @if (($m = $x->money()) !== null)<b>{{ $m }}</b><small>{{ $x->cur() }}</small>@elseif ($x->text('mark'))<b class="t">{{ $x->text('mark') }}</b>@endif
            @if ($dl !== null)<span class="fx-due {{ $dl < 0 ? 'late' : ($dl < 3 ? 'soon' : '') }}">{{ $x->label('next') }} <b>{{ $x->left('next') }}</b></span>@endif
            @if ($x->text('last'))<small class="sub">{{ $x->label('last') }} {{ $x->text('last') }}</small>@endif
        </div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
