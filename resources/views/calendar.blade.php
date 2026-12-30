@extends('layouts.app')
@section('title', 'التقويم — ' . $start->translatedFormat('F Y'))
@section('content')
@php
    $F = \App\Support\Platform\Modules\Face::class;
    $names = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
    $today = now()->toDateString(); $mq = $start->format('Y-m');
    $lead = $start->dayOfWeek; $dim = $start->daysInMonth;
    $n = fn ($d) => count($days[$d] ?? []);
    $all = []; for ($i = 0; $i < $dim; $i++) $all[] = $start->copy()->addDays($i)->toDateString();
    $max = max(1, ...array_map($n, $all)); $sum = array_sum(array_map($n, $all));
    // الأكثر ازدحاماً: أوّلُ يومٍ بلغ الذروة
    $peak = $sum ? collect($all)->first(fn ($d) => $n($d) === $max) : null;
    // مفتاحُ الألوان: لونُ الوحدة لونُ مجموعتها، والعددُ بجانب الاسم فلا يُقرأ اللونُ وحده
    $look = []; $key = [];
    foreach ($days as $dk => $evs) { if (! in_array($dk, $all, true)) continue; foreach ($evs as $e) { $look[$e['module']] ??= hub_mod_look($e['module']); $key[$e['module']] = ($key[$e['module']] ?? 0) + 1; } }
    foreach ($days as $evs) foreach ($evs as $e) $look[$e['module']] ??= hub_mod_look($e['module']);
    arsort($key);
    $mods = collect($days)->flatten(1)->pluck('mlabel', 'module');
    $go = fn ($d, $view = null) => route('calendar', array_filter(['m' => substr($d, 0, 7), 'd' => $d, 'v' => $view ?? ($week ? 'week' : null)]));
@endphp
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>الأدوات</span><span aria-hidden="true">‹</span><b>التقويم الموحّد</b></nav>
        <h2>📅 التقويم الموحّد</h2>
        <div class="sub">مواعيدك من كل الوحدات، بصلاحياتك ونطاقك.</div>
    </div>
    <div class="pe-seg" role="group" aria-label="مدى العرض">
        <a href="{{ $go($day, '') }}" @if (! $week) aria-current="true" @endif>شهر</a>
        <a href="{{ $go($day, 'week') }}" @if ($week) aria-current="true" @endif>أسبوع</a>
    </div>
</div>

{{-- كثافةُ الشهر: عمودٌ لكل يوم، وارتفاعُه مواعيدُه، ولونُه من أين جاءت --}}
<section class="pe-river" aria-label="كثافة الشهر">
    <header>
        <a class="pe-step" href="{{ route('calendar', ['m' => $prev]) }}" aria-label="الشهر السابق" title="الشهر السابق">→</a>
        <h3>{{ $F::month($start) }} <small>{{ $start->year }}</small></h3>
        <a class="pe-step" href="{{ route('calendar', ['m' => $next]) }}" aria-label="الشهر التالي" title="الشهر التالي">←</a>
        @if (! $start->isSameMonth(now()))<a class="btn ghost sm" href="{{ route('calendar') }}">اليوم</a>@endif
        <p><b>{{ $sum }}</b> موعداً @if ($peak)<span>أكثفُها <a href="{{ $go($peak) }}" data-pe-day="{{ $peak }}">{{ $F::weekday(\Illuminate\Support\Carbon::parse($peak)) }} {{ (int) substr($peak, 8) }}</a> وفيه {{ $max }}</span>@endif
            @if ($overflow > 0)<span class="bdg wn">أُخفي {{ $overflow }} حدثاً في أيام مزدحمة</span>@endif</p>
    </header>
    <ol>
        @foreach ($all as $d)
            @php $c = \Illuminate\Support\Carbon::parse($d); @endphp
            <li class="{{ $c->isFriday() || $c->isSaturday() ? 'off' : '' }} {{ $d === $today ? 'now' : '' }}">
                <a href="{{ $go($d) }}" data-pe-day="{{ $d }}" @if ($d === $day) aria-current="date" @endif aria-label="{{ $F::weekday($c) }} {{ $c->day }}: {{ $n($d) }} موعد">
                    <span style="--n:{{ $n($d) }};--m:{{ $max }}">@foreach ($days[$d] ?? [] as $e)<i style="--mh:{{ $look[$e['module']]['color'] }}"></i>@endforeach</span><b>{{ $c->day }}</b></a>
            </li>
        @endforeach
    </ol>
    @if ($key)<ul class="pe-key">@foreach (array_slice($key, 0, 8, true) as $k => $c)<li style="--mh:{{ $look[$k]['color'] }}"><i></i>{{ $mods[$k] ?? $k }} <b>{{ $c }}</b></li>@endforeach
        @if (count($key) > 8)<li>وحداتٌ أخرى ({{ count($key) - 8 }}) <b>{{ array_sum(array_slice($key, 8)) }}</b></li>@endif</ul>@endif
</section>

@if ($week)
<div class="pe-week">
    @foreach ($weekDays as $d)
        @php $c = \Illuminate\Support\Carbon::parse($d); $evs = $days[$d] ?? []; @endphp
        <section class="{{ $d === $today ? 'now' : '' }} {{ $evs ? '' : 'free' }}" aria-label="{{ $F::weekday($c) }} {{ $c->day }}">
            <header><b>{{ $c->day }}</b><span>{{ $F::weekday($c) }}<small>{{ $evs ? count($evs) . ' ' . (count($evs) > 2 && count($evs) < 11 ? 'مواعيد' : 'موعد') : 'فارغ' }}</small></span></header>
            <ul>@foreach ($evs as $e)<li style="--mh:{{ $look[$e['module']]['color'] }}"><a href="{{ route('m.show', [$e['module'], $e['id']]) }}"><b>{{ $e['name'] !== '' ? $e['name'] : $e['mlabel'] }}</b><small>{{ $e['label'] }}</small></a></li>@endforeach</ul>
        </section>
    @endforeach
</div>
@else
<div class="pe-cal" data-pe-cal>
    <div class="pe-month">
        @foreach ($names as $nm)<span class="wd">{{ $nm }}</span>@endforeach
        @for ($i = 0; $i < $lead; $i++)<span aria-hidden="true"></span>@endfor
        @foreach ($all as $d)
            @php $evs = $days[$d] ?? []; @endphp
            <a class="{{ $d === $today ? 'now' : '' }} {{ $evs ? '' : 'free' }}" href="{{ $go($d) }}" data-pe-day="{{ $d }}" @if ($d === $day) aria-current="date" @endif
               style="--w:{{ round(count($evs) / $max * 100) }}%" aria-label="{{ (int) substr($d, 8) }}، {{ count($evs) }} موعد">
                <b>{{ (int) substr($d, 8) }}</b>
                @if ($evs)<span class="dots">@foreach ($evs as $e)<i style="--mh:{{ $look[$e['module']]['color'] }}"></i>@endforeach</span>
                    <small>{{ \Illuminate\Support\Str::limit($evs[0]['name'] !== '' ? $evs[0]['name'] : $evs[0]['mlabel'], 26) }}</small>
                    @if (count($evs) > 1)<em>+{{ count($evs) - 1 }}</em>@endif @endif
            </a>
        @endforeach
    </div>
    <aside class="pe-day" id="day" aria-live="polite">
        @foreach ($all as $d)
            @php $c = \Illuminate\Support\Carbon::parse($d); $evs = $days[$d] ?? []; $far = (int) now()->startOfDay()->diffInDays($c, false); @endphp
            <section data-pe-agenda="{{ $d }}" @if ($d !== $day) hidden @endif>
                <header><b>{{ $c->day }}</b><span>{{ $F::weekday($c) }}<small>{{ $far === 0 ? 'اليوم' : ($far === 1 ? 'غداً' : ($far === -1 ? 'أمس' : ($far > 0 ? 'بعد ' . $far . ' يوماً' : 'قبل ' . -$far . ' يوماً'))) }}</small></span>
                    <a class="btn ghost xs" href="{{ $go($d, 'week') }}">أسبوعُه</a></header>
                @forelse ($evs as $e)
                    <a class="ev" style="--mh:{{ $look[$e['module']]['color'] }}" href="{{ route('m.show', [$e['module'], $e['id']]) }}"><i aria-hidden="true">{{ $look[$e['module']]['icon'] }}</i><span><b>{{ $e['name'] !== '' ? $e['name'] : $e['mlabel'] }}</b><small>{{ $e['label'] }}، {{ $e['mlabel'] }}</small></span></a>
                @empty
                    <p class="nil">لا مواعيد في هذا اليوم.</p>
                @endforelse
            </section>
        @endforeach
    </aside>
</div>
@endif
@if (! $sum)<p class="pe-none">لا مواعيد هذا الشهر</p>@endif
<script @cspNonce src="{{ asset('js/pages-people.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
