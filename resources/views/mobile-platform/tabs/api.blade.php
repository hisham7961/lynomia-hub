{{-- الـAPI والقدرات (§26–31): معلوماتُ العقد + مُستكشِفُ المسارات + سجلُّ القدرات
     + المزامنة/التغطية + OpenAPI — كلُّه من MobileOpenApi الحيّ (لا سجلَّ ثانٍ، لا سرّ). --}}
@php
    $areas = $caps['areas'] ?? [];
    $sync = $caps['sync'] ?? [];
    $total = collect($areas)->sum(fn ($a) => $a['count'] ?? 0);
    $base = fn (array $q = []) => route('mobileplatform.index', array_merge(['tab' => 'api'], $q));
    $shown = $areaFilter !== '' ? array_intersect_key($areas, [$areaFilter => true]) : $areas;
@endphp

<section class="tc-spec">
    <div><h3>عقدُ الـMobile API</h3><b class="mono ltr">{{ $api['namespace'] }}</b><span>v{{ $api['version'] }} · {{ number_format($api['route_count']) }} مساراً، {{ $total }} نقطةٌ في {{ count($areas) }} مجال</span></div>
    <dl>
        <div><dt>المصادقة</dt><dd>{{ $api['auth'] }}</dd></div>
        <div><dt>مُعرّفُ الطلب</dt><dd>{{ $api['request_id'] }}</dd></div>
        <div><dt>مواصفةُ OpenAPI</dt><dd>حيّةٌ مُولَّدةٌ من المسارات ({{ $caps['openapi']['generator'] ?? '' }}) <a href="{{ $api['openapi_url'] }}" target="_blank" rel="noopener">عرض ↗</a></dd></div>
    </dl>
</section>

{{-- مُستكشِفُ المسارات — للقراءة فقط، مجموعٌ بالمجال، مُرشَّحٌ بالمجال/المصادقة --}}
<section class="tc-routes">
    <nav aria-label="المجالات">
        <a href="{{ $base(['auth' => $authFilter]) }}" @if ($areaFilter === '') aria-current="true" @endif>كلُّ المجالات <b>{{ $total }}</b></a>
        @foreach ($areas as $key => $a)
            <a href="{{ $base(['area' => $key, 'auth' => $authFilter]) }}" @if ($areaFilter === $key) aria-current="true" @endif>{{ $key }} <b>{{ $a['count'] }}</b></a>
        @endforeach
    </nav>
    <div>
        <h3>مُستكشِفُ المسارات</h3>
        <div class="tc-rooms" aria-label="المصادقة">
            <a href="{{ $base(['area' => $areaFilter]) }}" @if ($authFilter === '') aria-current="true" @endif>الكل</a>
            <a href="{{ $base(['area' => $areaFilter, 'auth' => 'mobile.session']) }}" @if ($authFilter === 'mobile.session') aria-current="true" @endif>جلسةٌ مطلوبة</a>
            <a href="{{ $base(['area' => $areaFilter, 'auth' => 'public']) }}" @if ($authFilter === 'public') aria-current="true" @endif>عامّة</a>
        </div>
        @foreach ($shown as $key => $a)
            @php $eps = $authFilter !== '' ? array_filter($a['endpoints'], fn ($e) => $e['auth'] === $authFilter) : $a['endpoints']; @endphp
            @if (! empty($eps))
                <h4>{{ $key }} <small>{{ count($eps) }}</small></h4>
                <ul>
                    @foreach ($eps as $e)
                        <li class="{{ $e['method'] === 'GET' ? 'get' : ($e['method'] === 'DELETE' ? 'del' : 'put') }}"><b class="mono">{{ $e['method'] }}</b><span class="mono ltr">{{ $e['path'] }}</span><small class="mono ltr">{{ $e['name'] }}</small><em>{{ $e['auth'] === 'mobile.session' ? 'جلسة' : 'عامّة' }}</em></li>
                    @endforeach
                </ul>
            @endif
        @endforeach
    </div>
</section>

{{-- المزامنة دون اتصال + تغطيةُ التصنيف (§30/§31) --}}
@php $cov = $sync['coverage'] ?? []; $covT = max(1, array_sum($cov)); @endphp
<section class="tc-plain">
    <h3>المزامنة دون اتّصال — التغطية <small>كلُّ وحدةٍ تُصنَّف من <span class="mono">hub_sync_class</span></small></h3>
    <ul class="tc-av">@foreach ($cov as $cls => $n)<li class="t-g" style="--w:{{ max(1, round($n * 100 / $covT)) }}%"><span class="mono">{{ $cls }}</span><b>{{ number_format($n) }}</b></li>@endforeach</ul>
    <p class="sub">النقطة <span class="mono ltr">{{ $sync['endpoint'] ?? '—' }}</span>، التصنيفُ الافتراضيّ <span class="mono">{{ $sync['default_class'] ?? '—' }}</span>، والصفحةُ {{ $sync['page']['default_limit'] ?? '—' }} صفّاً وأقصاها {{ $sync['page']['max_limit'] ?? '—' }} (keyset cursor + tombstones).</p>
</section>

{{-- سجلُّ القدرات: المصادقة/الأكواد/التزامن/عدمُ التكرار --}}
<section class="tc-plain">
    <h3>سجلُّ القدرات</h3>
    <dl class="tc-srcs">
        <div><dt>عقدُ المصادقة</dt><dd>{{ $caps['auth']['type'] ?? '—' }} · MFA: {{ implode('، ', (array) ($caps['auth']['mfa']['methods'] ?? [])) }} · Step-Up: {{ implode('، ', (array) ($caps['auth']['step_up']['methods'] ?? [])) }}</dd></div>
        <div><dt>أكوادُ الخطأ</dt><dd>{{ count($caps['error_codes']['reused'] ?? []) }} مُعادٌ استعمالُه، {{ count($caps['error_codes']['mobile_added'] ?? []) }} خاصٌّ بالجوال، موحَّدةٌ مع /api/v1</dd></div>
        <div><dt>التزامن (Optimistic Lock)</dt><dd>{{ $caps['concurrency']['optimistic_lock'] ?? '—' }}</dd></div>
        <div><dt>عدمُ التكرار</dt><dd>ترويسة {{ $caps['idempotency']['header'] ?? '—' }} — مالكُها: {{ $caps['idempotency']['owner'] ?? '—' }}</dd></div>
        <div><dt>الرابطُ العميق</dt><dd>{{ $caps['deep_link']['source_of_truth'] ?? '—' }}</dd></div>
    </dl>
</section>

{{-- حالاتُ «غير مُهيّأ» الصادقة (§57) — حضورٌ لا قيمة --}}
<section class="tc-plain">
    <h3>قدراتٌ تعتمد ضبطاً خارجيّاً <small>لا سرَّ يُعرَض هنا</small></h3>
    <ul class="tc-checks">
        <li class="{{ ($caps['not_configured']['push_fcm']['status'] ?? '') === 'CONFIGURED' ? 't-ok' : 't-g' }}"><b>الدفع (FCM)</b><span class="tc-lamp">{{ $caps['not_configured']['push_fcm']['status'] ?? '—' }}</span><small>{{ $caps['not_configured']['push_fcm']['behavior_when_absent'] ?? '—' }}</small></li>
        <li class="t-g"><b>APNs المباشر</b><span class="tc-lamp">{{ $caps['not_configured']['push_apns']['status'] ?? '—' }}</span><small>{{ $caps['not_configured']['push_apns']['note'] ?? '—' }}</small></li>
    </ul>
</section>
