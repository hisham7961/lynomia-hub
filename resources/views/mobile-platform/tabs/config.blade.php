{{-- التطبيق والإطلاق (§20–25، §38–39): إعداداتُ الإصدار (تُحرَّر هنا · 2.1)، معاينةُ
     app-config الحيّة + فعّاليّةُ بوّابةِ التحديث، الروابطُ العميقة ووثائقُها العالميّة،
     مُختبِرٌ دلاليّ، وقائمةُ فحصِ الإطلاق. قراءةٌ صرفة، قيمٌ حقيقيّة، وحالاتٌ صادقة. --}}
@php
    use Illuminate\Support\Str;
    $tone = fn ($s) => \App\Support\Mobile\MobilePlatform::TONE[$s] ?? 'g';
    $lbl  = fn ($s) => \App\Support\Mobile\MobilePlatform::LABEL[$s] ?? $s;
    $R = \App\Support\Mobile\MobilePlatform::READY;
    $NC = \App\Support\Mobile\MobilePlatform::NOT_CONFIGURED;
    // «اضبط ←» يفتح حقلَ المفتاح في محرّر هذا المركز (لا صفَّ قراءةٍ في شاشة الإعدادات)
    $set = fn ($anchor) => \App\Support\Mobile\MobileSettings::editUrl($anchor);
    $yn = fn ($b) => $b ? 'نعم' : 'لا';
    $tcT = fn ($t) => ['ok' => 't-ok', 'wn' => 't-wn', 'bad' => 't-bad'][$t] ?? 't-g';
@endphp

{{-- ═══ الإصدارات وبوّابة التحديث (§20/§23) — حالتُها هنا، وتُحرَّر في النموذج أدناه ═══ --}}
<section class="tc-gatebar">
    <h3>إصداراتُ التطبيق وبوّابةُ التحديث <small>ما دون الأدنى يقف عند البوّابة حين تُفعَّل</small></h3>
    @foreach (['ios' => 'iOS', 'android' => 'Android'] as $k => $name)
        @php $v = $versions[$k]; $vs = $v['invalid'] ? ['t-bad', 'ضبطٌ باطل (الأدنى > الأحدث)'] : (($v['min'] !== '' || $v['latest'] !== '') ? ['t-ok', 'مضبوط'] : ['t-g', 'غير مُهيّأ']); @endphp
        <article class="{{ $vs[0] }}">
            <div class="who"><b>{{ $name }}</b><span class="tc-lamp">{{ $vs[1] }}</span></div>
            <div class="rail"><p>إصداراتٌ أقدم</p><p class="min"><b class="mono">{{ $v['min'] ?: '—' }}</b>الأدنى</p><p class="new"><b class="mono">{{ $v['latest'] ?: '—' }}</b>الأحدث</p></div>
            <div class="act"><small>رابطُ المتجر {{ $v['store'] ? 'مضبوط' : 'غير مضبوط' }}</small><a class="btn ghost xs" href="{{ $set('mobile.min_version_' . $k) }}">اضبط ←</a></div>
        </article>
    @endforeach
    <p>الإلزامُ بالتحديث (force update): <span class="bdg {{ $versions['force_update'] ? 'wn' : 'g' }}">{{ $versions['force_update'] ? 'مُفعَّل' : 'مُعطَّل' }}</span>
        بوّابةُ الحجب: <span class="bdg {{ $versions['gate_active'] ? $tone($R) : $tone($NC) }}">{{ $versions['gate_active'] ? 'فعّالة' : 'غير مُهيّأة (لا حجب)' }}</span>
        <a class="btn ghost xs" href="{{ $set('mobile.force_update') }}">في المحرّر أدناه ←</a></p>
</section>

{{-- ═══ محرّرُ الإعدادات (خطّةُ التطبيق · 2.1) — بدل hub:set ═══ --}}
@include('mobile-platform.tabs._settings_form', ['section' => 'release'])
@include('mobile-platform.tabs._settings_form', ['section' => 'deeplinks'])

{{-- ═══ معاينةُ app-config الحيّة + فعّاليّةُ بوّابةِ التحديث (§21/§23) ═══ --}}
<section class="tc-plain">
    <h3>معاينةُ app-config الحيّة <small>ما يتلقّاه العميلُ فعلاً من <span class="mono ltr">GET /{{ \App\Support\Mobile\MobileOpenApi::PREFIX }}/app-config</span></small></h3>
    <form method="GET" class="tc-pick">
        <input type="hidden" name="tab" value="config">
        <label>إصدارُ عميلِ iOS <input class="inp" type="text" name="cv_ios" value="{{ $cvInput['ios'] }}" placeholder="مثال 1.2.0"></label>
        <label>إصدارُ عميلِ Android <input class="inp" type="text" name="cv_android" value="{{ $cvInput['android'] }}" placeholder="مثال 1.2.0"></label>
        <button class="btn ghost sm" type="submit">افحص</button>
    </form>
    <div class="tc-mock">
        @foreach (['ios' => 'iOS', 'android' => 'Android'] as $k => $name)
            @php $p = $preview[$k]; $cv = $cvInput[$k]; @endphp
            <div class="tc-phone wide">
                <h4>{{ $name }}</h4>
                @if (empty($p))
                    <p>تعذّرت المعاينة</p>
                @else
                    <p class="verdict {{ $cv === '' ? 't-g' : (! empty($p['update_required']) ? 't-wn' : 't-ok') }}">
                        <small>تحديثٌ مطلوبٌ لـ<span class="mono">{{ $cv !== '' ? $cv : 'إصدارٍ غير مُحدَّد' }}</span></small>
                        <b>@if ($cv === '')أدخِل إصداراً للفحص @elseif (! empty($p['update_required']))نعم — تحجبه البوّابة @else لا — يمرّ@endif</b></p>
                    <dl>
                        <div><dt>نسخةُ عقدِ الـAPI</dt><dd class="mono">{{ $p['mobile_api_version'] ?? '—' }}</dd></div>
                        <div><dt>الدخولُ متاح</dt><dd>{{ $yn(! empty($p['login_available'])) }}</dd></div>
                        <div><dt>الصيانة</dt><dd>{{ $yn(! empty($p['maintenance'])) }}</dd></div>
                        <div><dt>الإقفال</dt><dd>{{ $yn(! empty($p['lockdown'])) }}</dd></div>
                        <div><dt>حدُّ {{ $name }} الأدنى</dt><dd class="mono">{{ ($p['version_gate'][$k]['min'] ?? '') ?: '—' }}</dd></div>
                        <div><dt>رابطُ المتجر</dt><dd class="mono">{{ Str::limit((string) ($p['store_urls'][$k] ?? ''), 40, '…') ?: '—' }}</dd></div>
                    </dl>
                @endif
            </div>
        @endforeach
    </div>
    <p class="sub">«تحديثٌ مطلوب» إشارةُ عرضٍ من البوّابة (لا تُخوِّل شيئاً) — تُحسَب بـ<span class="mono">version_compare</span> على الحدِّ الأدنى.</p>
</section>

{{-- ═══ الروابطُ العميقة ووثائقُها العالميّة (§25/§39) ═══ --}}
<section class="tc-plain">
    <h3>الروابطُ العميقة والوثائقُ العالميّة <small>حتى تُضبط المعرّفات تُخدَم وثيقةٌ صحيحةُ البنية تربط صفرَ تطبيق</small></h3>
    <ul class="tc-checks">
        @foreach ([['iOS (Universal Links)', 'apple', 'aasa', 'AASA'], ['Android (App Links)', 'android', 'assetlinks', 'assetlinks']] as [$ln, $lk, $wk, $wl])
            <li class="{{ $tcT($tone($dl[$lk]['state'])) }}"><b>{{ $ln }}</b><span class="tc-lamp">{{ $lbl($dl[$lk]['state']) }}</span>
                <small>الوثيقة: @if ($wellknown['serve'])<a href="{{ $wellknown[$wk . '_url'] }}" target="_blank" rel="noopener">{{ $wl }} ↗</a>@else مُعطَّلة @endif، حالتُها الحيّة {{ $wellknown[$wk]['status'] }}</small></li>
        @endforeach
    </ul>
</section>

{{-- ═══ مُختبِرُ الرابطِ العميقِ الدلاليّ (§24) ═══ --}}
<section class="tc-plain">
    <h3>مُختبِرُ الرابطِ العميقِ الدلاليّ <small>يتحقّق من سجلِّ الوحدات ولا يجلب السجلَّ ولا بياناته</small></h3>
    <form method="GET" class="tc-pick">
        <input type="hidden" name="tab" value="config">
        <label>الوحدة <input class="inp ltr" type="text" name="dl_module" value="{{ $dlInput['module'] }}" placeholder="invoices"></label>
        <label>المُعرّف <input class="inp ltr" type="text" name="dl_id" value="{{ $dlInput['id'] }}" placeholder="id"></label>
        <label>الإجراء <input class="inp ltr" type="text" name="dl_action" value="{{ $dlInput['action'] }}" placeholder="action"></label>
        <button class="btn p sm" type="submit">افحص الرابط</button>
    </form>
    @if ($dlTest)
        @if (! $dlTest['registered'])
            <p class="tc-none">الوحدة «{{ $dlInput['module'] }}» غير مسجّلةٍ في سجلِّ الوحدات.</p>
        @elseif (! $dlTest['valid'])
            <p class="tc-none">الوحدةُ مسجّلةٌ لكن المُعرّف (id) مفقود.</p>
        @else
            <ol class="tc-way">
                <li><b>الوجهةُ القانونيّة</b><span class="mono ltr">{{ json_encode($dlTest['canonical'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</span></li>
                <li><b>المسارُ المُلتقَط</b><span class="mono ltr">{{ $dlTest['path'] }}</span></li>
                <li><b>الرابطُ العالميّ</b><span class="mono ltr">{{ $dlTest['url'] }}</span></li>
                <li><b>يفتحُ التطبيقَ فعلاً؟</b><span>{{ $dlTest['linkable'] ? 'نعم — الروابطُ مضبوطة' : 'لا بعد — الروابطُ غير مُهيّأة (سيفتح الويب)' }}</span></li>
            </ol>
        @endif
    @endif
</section>

{{-- ═══ قائمةُ فحصِ الإطلاق (§38/§39) ═══ --}}
@php $ckOk = collect($checklist)->where('state', '!=', $NC)->count(); @endphp
<section class="tc-plain">
    <h3>قائمةُ فحصِ الإطلاق <small>{{ $ckOk }} من {{ count($checklist) }} جاهزة، والباقي معرّفاتٌ يوفّرها فريقُ التطبيق قبل النشر</small></h3>
    <ol class="tc-count">
        @foreach ($checklist as $item)
            <li class="{{ $item['state'] === $NC ? 't-g' : $tcT($tone($item['state'])) }}"><div><b>{{ $item['label'] }}</b><small>{{ $item['hint'] }}</small></div><span class="tc-lamp">{{ $lbl($item['state']) }}</span>@if ($item['state'] === $NC)<a class="btn ghost xs" href="{{ $set($item['anchor']) }}">اضبط ←</a>@endif</li>
        @endforeach
    </ol>
</section>
