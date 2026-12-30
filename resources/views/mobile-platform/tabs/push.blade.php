{{-- الدفع (§16–19): حالةُ المزوّدِ الصادقة (حضورٌ لا قيمة — لا مفتاحَ FCM قط)، عدُّ
     الرموزِ الحيّة، تفصيلُ التسليم (لماذا فشل)، سجلٌّ مُرشَّحٌ مُصفَّح، واختبارُ دفعٍ
     آمنٌ إلى جهازِ المُختبِرِ وحدَه عبر المزوّدِ القائم (لا تجاوزَ ضبط). قيمٌ حقيقيّةٌ فقط. --}}
@php
    $lbl  = fn ($s) => \App\Support\Mobile\MobilePlatform::LABEL[$s] ?? $s;
@endphp

{{-- رحلةُ الإشعار: من النظام عبر المزوّد إلى الأجهزة — والحلقةُ الناقصةُ مقطوعة --}}
<section class="tc-relay {{ $push['configured'] ? '' : 'cutoff' }}">
    <h3>حالةُ مزوّد الدفع</h3>
    <div class="n src"><b>النظام</b><small>{{ number_format($stats['recent_total']) }} محاولة في ٧ أيام</small></div>
    <div class="n mid"><b>{{ $lbl($push['state']) }}</b><small>{{ $push['driver'] }}@unless ($push['configured']) (الصفريّ — لا نجاحٌ مزيّف)@endunless</small><small>المطلوبُ في الإعداد: {{ $push['requested'] ?: '—' }}</small></div>
    <div class="n end"><b>{{ number_format($push['tokens_active']) }} رموزٌ حيّة</b><small>iOS {{ $push['tokens_ios'] }} · Android {{ $push['tokens_android'] }}</small></div>
    <p>في ٧ أيام: سُلِّم <b class="ok">{{ number_format($stats['recent_ok']) }}</b> وأخفق <b class="{{ $stats['recent_failed'] > 0 ? 'bad' : '' }}">{{ number_format($stats['recent_failed']) }}</b>.
        @unless ($push['configured'])المزوّدُ غير مُهيّأ، والتسليمُ يُسجَّل <span class="mono">not_configured</span> صدقاً. <a class="btn ghost xs" href="{{ \App\Support\Mobile\MobileSettings::editUrl('mobile.push_driver') }}">هيّئ المزوّد ←</a>@endunless</p>
</section>
{{-- حضورٌ لا قيمة: لا مفتاحَ خاصٌّ ولا رمزَ وصولٍ يُعرَض أبداً --}}
<ul class="tc-checks">
    <li class="{{ $push['has_project_id'] ? 't-ok' : 't-g' }}"><b>معرّفُ مشروع FCM</b><span class="tc-lamp">{{ $push['has_project_id'] ? 'مضبوط' : 'غير مضبوط' }}</span></li>
    <li class="{{ ! empty($push['has_service_account']) ? 't-ok' : 't-g' }}"><b>حسابُ خدمة Firebase</b><span class="tc-lamp">{{ ! empty($push['has_service_account']) ? 'مضبوط' : 'غير مضبوط' }}</span><small>يُسكّ منه رمزُ OAuth ويُجدَّد تلقائيّاً</small></li>
    <li class="{{ $push['has_access_token'] ? 't-ok' : 't-g' }}"><b>رمزُ وصولِ FCM (احتياطيّ)</b><span class="tc-lamp">{{ $push['has_access_token'] ? 'مضبوط' : 'غير مضبوط' }}</span><small>لا يُعرَض المفتاحُ قط</small></li>
</ul>

@include('mobile-platform.tabs._settings_form', ['section' => 'push'])

{{-- اختبارُ دفعٍ آمن — إلى جهازِ المُختبِرِ وحدَه، عبر المزوّدِ القائم (لا تجاوز) --}}
<section class="tc-mint">
    <div><h3>اختبارُ دفعٍ آمن</h3>
    <p>يُرسِل إشعاراً تجريبيّاً عامّاً إلى <b>أجهزتِك أنت</b> وحدَها عبر المزوّدِ القائم — دون تجاوزِ ضبط،
        ونتيجةٌ صادقة، ومُدقَّق. لك حاليّاً <b>{{ number_format($myTokens) }}</b> جهازٌ مُسجَّل.</p></div>
    <form method="POST" action="{{ route('mobileplatform.push.test') }}"
          data-confirm-native="إرسالُ إشعارٍ تجريبيٍّ إلى أجهزتِك؟">@csrf
        <button type="submit" class="btn p sm" @disabled($myTokens === 0)>📨 أرسِل اختباراً لجهازي</button>
        @if ($myTokens === 0)<span class="sub"> — لا جهازَ مُسجَّلٌ باسمك بعد</span>@endif
    </form>
</section>

{{-- تفصيلُ التسليم آخرَ ٧ أيام: لماذا (حالةٌ + صنفُ خطأٍ تقنيّ) لا مجرّدَ رقم --}}
<section class="tc-plain">
    <h3>تفصيلُ التسليم <small>آخرَ {{ $breakdown['days'] }} أيام، {{ number_format($breakdown['total']) }} محاولة</small></h3>
    @if (empty($breakdown['statuses']))
        <p class="tc-none">لا محاولاتِ تسليمٍ في المدّة.</p>
    @else
        <div class="tc-two">
            <ul class="tc-av">@foreach ($breakdown['statuses'] as $st => $n)<li class="{{ in_array($st, ['sent', 'delivered'], true) ? 't-ok' : ($st === 'failed' ? 't-bad' : 't-g') }}" style="--w:{{ max(1, round($n * 100 / max(1, $breakdown['total']))) }}%"><span class="mono">{{ $st }}</span><b>{{ number_format($n) }}</b></li>@endforeach</ul>
            @if (! empty($breakdown['errors']))
                <div><h4>أصنافُ الإخفاق</h4><ul class="tc-av">@foreach ($breakdown['errors'] as $cat => $n)<li class="t-bad" style="--w:{{ max(1, round($n * 100 / max(1, max($breakdown['errors'])))) }}%"><span class="mono">{{ $cat }}</span><b>{{ number_format($n) }}</b></li>@endforeach</ul></div>
            @endif
        </div>
    @endif
</section>

{{-- سجلُّ التسليم — مُرشَّحٌ مُصفَّح، صفوفٌ آمنةٌ بالبناء (لا رمزَ ولا نصَّ إشعار) --}}
<section class="tc-plain">
    <h3>سجلُّ محاولاتِ التسليم</h3>
    <form method="GET" class="tc-pick">
        <input type="hidden" name="tab" value="push">
        <select class="inp" name="status" aria-label="الحالة">
            <option value="">كلُّ الحالات</option>
            @foreach (\App\Models\PushDelivery::STATUSES as $st)
                <option value="{{ $st }}" @selected($filters['status'] === $st)>{{ $st }}</option>
            @endforeach
        </select>
        <select class="inp" name="provider" aria-label="المزوّد">
            <option value="">كلُّ المزوّدين</option>
            @foreach (\App\Models\PushToken::PROVIDERS as $pv)
                <option value="{{ $pv }}" @selected($filters['provider'] === $pv)>{{ $pv }}</option>
            @endforeach
        </select>
        <button class="btn ghost sm" type="submit">ترشيح</button>
    </form>
    @include('mobile-platform.tabs._deliveries_table', ['rows' => $log])
    {{ $log->links('partials.pagination_simple') }}
</section>
