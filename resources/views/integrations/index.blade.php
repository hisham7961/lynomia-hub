@extends('layouts.app')
@section('title', 'مركز التكاملات')
@section('content')
@php
    $I = \App\Support\Ops\Integrations::class; $ago = fn ($t) => \Illuminate\Support\Carbon::parse($t)->diffForHumans();
    $tcTone = fn ($i) => $I::HEALTH_TONE[$i['health'] ?? $I::UNKNOWN] ?? 'g';
    $tcSort = ['bad' => 0, 'wn' => 1, 'ok' => 2, 'g' => 3]; $tcAt = collect($installed)->sortBy(fn ($i) => $tcSort[$tcTone($i)] ?? 4)->keys()->first();
    $tcBy = collect($installed)->countBy(fn ($i) => $i['health'] ?? $I::UNKNOWN);
    // سجلُّ العمليات: آخرُ نجاحٍ وآخرُ فشلٍ لكلِّ قناةٍ على خطٍّ واحد، الأحدثُ أولاً
    $tcLog = [];
    foreach ($installed as $tk => $i) { foreach (['last_ok_at' => true, 'last_fail_at' => false] as $c => $good) if (! empty($i[$c])) $tcLog[] = ['at' => (string) $i[$c], 'ok' => $good, 'k' => $tk, 'i' => $i]; }
    usort($tcLog, fn ($a, $b) => [$b['at'], $a['k']] <=> [$a['at'], $b['k']]);
@endphp
<div class="hero">
    <div><h2>🔌 مركز التكاملات</h2><div class="sub">كل ما يربط الهَب بالخارج وحالتُه الآن. اختر عقدةً لترى ما عندها.</div></div>
    <a class="btn p sm" href="{{ route('integrations.guide') }}">📖 دليل الربط</a>
</div>

<div class="tc-board" data-tc-set="{{ $tcAt }}" data-tc-far>
    <ul class="tc-key" aria-label="الأنظمة بحسب حالتها">
        @foreach ($I::HEALTH_LABELS as $hk => $hl)
            <li class="{{ 't-' . ($I::HEALTH_TONE[$hk] ?? 'g') }} {{ $tcBy->get($hk) ? '' : 'nil' }}"><i aria-hidden="true"></i><b>{{ $tcBy->get($hk, 0) }}</b>{{ $hl }}</li>
        @endforeach
    </ul>
    <div class="tc-net">
        <svg aria-hidden="true"></svg>
        @foreach (['in' => ['in', 'both'], 'mid' => [], 'out' => ['out']] as $side => $dirs)
            @if ($side === 'mid')<div class="tc-hub"><b>{{ setting('app.name', 'Lynomia Hub') }}</b><small>{{ count($installed) }} قنوات</small></div>@continue @endif
            <div class="tc-side">
                @foreach ($installed as $tk => $i)
                    @continue(! in_array($i['dir'], $dirs, true))
                    <a class="tc-node {{ 't-' . $tcTone($i) }}" href="#tc-{{ $tk }}" data-tc-pick="{{ $tk }}" data-tone="{{ $tcTone($i) }}" data-dir="{{ $i['dir'] }}">
                        <i aria-hidden="true">{{ $i['icon'] }}</i><span><b>{{ \Illuminate\Support\Str::before($i['name'], ' —') }}</b><small>{{ $I::HEALTH_LABELS[$i['health'] ?? $I::UNKNOWN] ?? '' }}</small></span></a>
                @endforeach
            </div>
        @endforeach
    </div>
    <div class="tc-open">
        @foreach ($installed as $tk => $i)
            @php $hk = $i['health'] ?? $I::UNKNOWN; @endphp
            <section data-tc-panel="{{ $tk }}" id="tc-{{ $tk }}" class="{{ 't-' . $tcTone($i) }}">
                <header><h3>{{ $i['name'] }}</h3><span class="tc-lamp">{{ $I::HEALTH_LABELS[$hk] ?? $hk }}</span></header>
                <p><b>{{ $i['state'] }}</b>، {{ ['out' => 'يرسل من الهَب إلى الخارج', 'in' => 'يستقبل من الخارج', 'both' => 'في الاتجاهين'][$i['dir']] }}.</p>
                <p class="dimmer">{{ $i['desc'] }}</p>
                <dl>@foreach ($i['stats'] as $k => $v)<div><dt>{{ $k }}</dt><dd>{{ $v }}</dd></div>@endforeach</dl>
                <ol class="tc-beat">
                    <li class="{{ ! empty($i['last_ok_at']) ? 't-ok' : 't-g' }}">آخر نجاح <b>{{ ! empty($i['last_ok_at']) ? $ago($i['last_ok_at']) : 'لم يُسجَّل' }}</b></li>
                    <li class="{{ ! empty($i['last_fail_at']) ? 't-bad' : 't-g' }}">آخر فشل <b>{{ ! empty($i['last_fail_at']) ? $ago($i['last_fail_at']) : 'لم يُسجَّل' }}</b></li>
                </ol>
                @if (! empty($i['last_error']))<p class="tc-why"><small>سبب آخر فشل</small>{{ $i['last_error'] }}</p>@endif
                <a class="btn" href="{{ route($i['route']) }}">فتح الإعداد</a>
            </section>
        @endforeach
    </div>
</div>

<div class="tc-two">
    <section class="tc-log">
        <h3>سجل العمليات</h3>
        @if ($tcLog)
            <ol>@foreach ($tcLog as $l)<li class="{{ $l['ok'] ? 't-ok' : 't-bad' }}"><time title="{{ $l['at'] }}">{{ $ago($l['at']) }}</time><span><b>{{ \Illuminate\Support\Str::before($l['i']['name'], ' —') }}</b> {{ $l['ok'] ? 'نجح آخر نداء' : 'فشل آخر نداء' }}@if (! $l['ok'] && ! empty($l['i']['last_error']))<small>{{ $l['i']['last_error'] }}</small>@endif</span></li>@endforeach</ol>
        @else<p class="tc-none">لم يُسجَّل أي نداء بعد. يظهر أول نجاحٍ أو فشلٍ هنا فور وقوعه.</p>@endif
    </section>
    <section class="tc-api" id="apiusage">
        <h3>استخدام REST API <small>٧ أيام</small></h3>
        @if ($apiUsage['total']['requests'] > 0)
            @php $tcMax = max(1, ...array_map(fn ($t) => (int) $t['requests'], $apiUsage['tokens'] ?: [['requests' => 1]])); @endphp
            <p class="tc-say"><b>{{ number_format($apiUsage['total']['requests']) }}</b> طلب، <b class="{{ ($apiUsage['total']['error_rate'] ?? 0) > 10 ? 'txt-bad' : '' }}">{{ $apiUsage['total']['error_rate'] }}٪</b> أخطاء (≥400، {{ $apiUsage['total']['errors'] }} خطأ)، ومتوسط الرد <b>{{ $apiUsage['total']['avg_ms'] ?? '—' }}ms</b></p>
            <ul>@foreach (array_slice($apiUsage['tokens'], 0, 10) as $t)
                <li><span><b>{{ $t['name'] }}</b> {{ $t['user'] ?? '—' }}</span>
                    <i aria-hidden="true" style="--w:{{ round($t['requests'] / $tcMax * 100) }}%;--e:{{ min(100, (float) ($t['error_rate'] ?? 0)) }}%"></i>
                    <small>{{ number_format($t['requests']) }} طلباً، {{ $t['errors'] }} أخطاء ({{ $t['error_rate'] }}٪)، {{ $t['avg_ms'] ?? '—' }}ms</small></li>
            @endforeach</ul>
        @else<p class="tc-none">لا طلبات API خلال ٧ أيام.</p>@endif
    </section>
</div>

<h3 class="secttl">أين تُضبط كل قناة</h3>
<nav class="tc-doors" aria-label="إعدادات التكاملات">
    @foreach ([
        ['integrations.odoo', '🧩', 'أودو', 'الاتصال الافتراضي والخوادم الإضافية واختبارها، وأين ترتبط الوحدات، وقنوات البيع لكل مشروع'],
        ['connect.index', '🔌', 'الموصلات', 'حسابات المتاجر والإعلانات والدفع والشحن: تُربط وتُسند إلى شركاتها ويُعرف حال كل منها'],
        ['webhooks.index', '🪝', 'Webhooks صادرة', 'اشتراكات بثّ الأحداث بتوقيع HMAC وسجل المحاولات والإعادات'],
        ['hooks.index', '📥', 'الويبهوك الوارد', 'نقاط استقبالٍ من n8n والنماذج والخدمات برابطٍ موقّع (HMAC)'],
        ['integrations.n8n', '🔗', 'n8n، سير العمل', 'ربط مثيل n8n على خادمك (Docker) في الاتجاهين عبر الويبهوك'],
        ['profile.edit', '🔑', 'مفاتيح REST API', 'توليد المفاتيح وتدويرها وإبطالها من ملفك الشخصي'],
        ['integrations.messaging', '📨', 'مركز المراسلة', 'تلجرام والبريد وداخل التطبيق: الحالة والاختبار والإعادة'],
        ['ops.index', '📤', 'طوابير التشغيل', 'نبضات الوظائف المجدولة وطوابير الرسائل في مركز التشغيل'],
    ] as [$rt, $ic, $nm, $wh])
        <a href="{{ route($rt) }}"><i aria-hidden="true">{{ $ic }}</i><b>{{ $nm }}</b><span>{{ $wh }}</span></a>
    @endforeach
</nav>

<h3 class="secttl">ماذا يمكن أن نربط؟</h3>
<p class="tc-none">ما يُقرأ من حسابه مباشرة في <a href="{{ route('connect.catalogue') }}">دليل المزودين</a>. وهذه طرق ما سواه.</p>
<ul class="tc-roads" aria-label="طرق الربط الثلاثة">
    <li><i class="w1" aria-hidden="true"></i><b>ويبهوك خارج</b> الهَب يبثّ الحدث</li>
    <li><i class="w2" aria-hidden="true"></i><b>REST API داخل</b> الخارج يكتب في القسم الذي تريد</li>
    <li><i class="w3" aria-hidden="true"></i><b>تكاملٌ أصيل</b> مبنيٌّ في الهَب</li>
</ul>
<div class="tc-cat">
@foreach ($catalog as [$group, $items])
    <section><h4>{{ $group }}</h4>
        <ul>@foreach ($items as [$name, $path, $how])
            <li class="{{ $path === 'أصيل' ? 'w3' : (str_contains($path, 'API') ? 'w2' : 'w1') }}"><b>{{ $name }}</b><em>{{ $path }}</em><span>{{ $how }}</span></li>
        @endforeach</ul></section>
@endforeach
</div>
<script src="{{ asset('js/pages-tech.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
