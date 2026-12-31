{{-- نظامٌ واحدٌ يُقال به شيءٌ عن شركة. المتغيّرات: $c، $names، $keeps --}}
@php
    use App\Support\Connect\Said;
    use App\Support\Connect\Shown\Clock;
    $place = $c->place();
@endphp
<article @class(['off' => $c->state === 'halted'])>
    <div class="who"><h3>@if ($place)<a href="{{ $place }}">{{ $c->name }}</a>@else{{ $c->name }}@endif</h3><small>{{ $c->provider }}@if (count($names) > 1)، {{ $c->companyName }}@endif @unless ($c->isOurs)، من حساب شركة أخرى @endunless</small></div>
    <div class="now"><b><span class="bdg {{ $c->tone() }}">{{ $c->said() }}</span></b>
        @if ($c->why)<small>{{ Said::why($c->why) }}</small>@endif
        @if ($c->needsSomebody())<small>{{ isset($keeps[$c->company]) ? '' : 'على من يدير الموصلات: ' }}{{ Said::of('next', $c->next) }}</small>@endif
        @if ($c->missing)<small>{{ implode('، ', array_map(static fn ($n, $what) => Said::of('missing', $what).': '.number_format($n), $c->missing, array_keys($c->missing))) }}</small>@endif</div>
    <div>@if ($c->until)<small>مكتمل حتى</small>{{ Clock::at($c->until) }}@endif
        @if ($c->rightEndsAt)<small>{{ $c->rightEndsAt->isPast() ? 'انتهت الصلاحية' : 'تنتهي الصلاحية' }} {{ Clock::on($c->rightEndsAt) }}</small>@endif</div>
    <div class="do">@if ($place && $c->needsSomebody() && isset($keeps[$c->company]))<a class="btn p sm" href="{{ $place }}">{{ Said::of('go', $c->next) }}</a>@elseif ($place)<a class="btn ghost sm" href="{{ $place }}">افتح</a>@elseif ($c->state === \App\Support\Connect\Shown\Connected::BY_FILE && $c->sources && \App\Support\Connect\Files\FileSources::areReady() && isset($keeps[$c->company]))@include('sources.files._link', ['company' => $c->company, 'sources' => $c->sources])@endif</div>
</article>
