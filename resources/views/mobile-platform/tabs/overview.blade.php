{{-- نظرةٌ عامّة (spec §7/§56): مؤشّراتٌ حقيقيّة + حالةُ التهيئة الصادقة (تكشف ما يحتاج
     ضبطاً) + بطاقةُ الجاهزية. قيمٌ حقيقيّةٌ فقط — لا بيانات وهميّة. --}}
@php
    $tone = fn ($s) => \App\Support\Mobile\MobilePlatform::TONE[$s] ?? 'g';
    $lbl  = fn ($s) => \App\Support\Mobile\MobilePlatform::LABEL[$s] ?? $s;
    $R = \App\Support\Mobile\MobilePlatform::READY;
    $NC = \App\Support\Mobile\MobilePlatform::NOT_CONFIGURED;
    $tcT = fn ($t) => ['ok' => 't-ok', 'wn' => 't-wn', 'bad' => 't-bad'][$t] ?? 't-g';
@endphp

{{-- الهاتفُ في الوسط يحمل ما يحدث الآن، والقدراتُ حوله موصولةٌ به بحالتها الصادقة --}}
@php
    $E = fn ($k) => \App\Support\Mobile\MobileSettings::editUrl($k);
    $caps = [
        ['الـMobile API', $R, 'مبنيّ', $ov['api']['openapi_url'], 'عرض OpenAPI'],
        ['الدفع (Push)', $ov['push']['state'], $ov['push']['configured'] ? $ov['push']['driver'] : null, $ov['push']['configured'] ? null : $E('mobile.push_driver'), 'هيّئ'],
        ['بوّابةُ الإصدار', $ov['ver']['gate_active'] ? $R : $NC, ($ov['ver']['ios']['invalid'] || $ov['ver']['android']['invalid']) ? 'ضبطٌ باطل' : null, $ov['ver']['gate_active'] ? null : $E('mobile.min_version_ios'), 'هيّئ'],
        ['روابطُ iOS العميقة (Universal Links)', $ov['dl']['apple']['state'], null, $ov['dl']['apple']['configured'] ? null : $E('mobile.dl_apple_team_id'), 'هيّئ'],
        ['روابطُ Android العميقة (App Links)', $ov['dl']['android']['state'], null, $ov['dl']['android']['configured'] ? null : $E('mobile.dl_android_fingerprints'), 'هيّئ'],
        ['الجلساتُ النشطة', $R, number_format($ov['sess']['active']), route('mobileplatform.index', ['tab' => 'devices']), 'إدارتها'],
    ];
@endphp
<section class="tc-orbit">
    <h3>حالةُ التهيئة</h3>
    <ul>
        @foreach ($caps as [$cl, $cs, $cn, $cu, $ca])
            <li class="{{ $tcT($tone($cs)) }}"><b>{{ $cl }}</b><span class="tc-lamp">{{ $lbl($cs) }}</span>@if ($cn)<small>{{ $cn }}</small>@endif @if ($cu)<a class="btn ghost xs" href="{{ $cu }}">{{ $ca }} ←</a>@endif</li>
        @endforeach
    </ul>
    <div class="tc-phone">
        <dl>
            <div class="top"><dt>جلساتٌ نشطة</dt><dd>{{ number_format($ov['sess']['active']) }}</dd><small>{{ number_format($ov['sess']['recent']) }} استُعملت آخرَ ٧ أيام</small></div>
            <div><dt>تنصيباتٌ مسجّلة</dt><dd>{{ number_format($ov['inst']['total']) }}</dd><small>iOS {{ $ov['inst']['ios'] }} · Android {{ $ov['inst']['android'] }}</small></div>
            <div><dt>رموزُ دفعٍ حيّة</dt><dd>{{ number_format($ov['push']['tokens_active']) }}</dd></div>
            <div><dt>مسارات الـMobile API</dt><dd>{{ $ov['api']['route_count'] }}</dd><small>العقد v{{ $ov['api']['version'] }}</small></div>
        </dl>
    </div>
</section>

{{-- بطاقةُ الجاهزية (§8): حالةُ كلِّ قدرة — مُنفَّذ/جاهز/غير مُهيّأ (لا READY مُزيّف) --}}
<section class="tc-plain">
    <h3>بطاقةُ جاهزيّةِ المنصّة <small>«غير مُهيّأ» تحتاج ضبطاً خارجيّاً قبل الإطلاق، لا عُطل</small></h3>
    <ul class="tc-checks">
        @foreach ($scorecard as $row)
            <li class="{{ $tcT($tone($row['state'])) }}"><b>{{ $row['label'] }}</b><span class="tc-lamp">{{ $lbl($row['state']) }}</span></li>
        @endforeach
    </ul>
</section>
