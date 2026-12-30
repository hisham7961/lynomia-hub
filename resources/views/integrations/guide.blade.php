@extends('layouts.app')
@section('title', 'دليل الربط')
@section('content')
<div class="hero">
    <div>
        <h2>📖 دليل الربط</h2>
        <div class="sub">الاتجاهان كاملين: ماذا يبثّ الهَب للخارج، وأين تنزل بيانات الخارج داخل الهَب.</div>
    </div>
    <a class="btn ghost sm" href="{{ route('integrations.index') }}">← مركز التكاملات</a>
</div>
<div class="tc-guidebook">
<nav aria-label="فصول الدليل"><a href="#g-out">⬅ الهَب يبثّ إليك</a><a href="#g-in">➡ بياناتك تنزل في الهَب</a><a href="#g-num">الأرقام المتحرّكة</a><a href="#g-cat">كتالوج الأحداث</a><a href="#g-odoo">أودو</a></nav>
<div class="pages">

{{-- ═══ الهَب يبثّ ═══ --}}
<section id="g-out">
    <h3>⬅ الهَب يبثّ إليك (Webhook)</h3>
    <div class="sub">
        <b>١) أنشئ اشتراكاً</b> في <a href="{{ route('webhooks.index') }}">مركز Webhooks</a> برابط الاستقبال عندك
        (في n8n: عقدة <span class="mono ltr">Webhook</span> ← انسخ رابط الإنتاج).<br>
        <b>٢) اختر الأحداث</b> — بالأنماط: <span class="mono ltr">*</span> كل شيء ·
        <span class="mono ltr">tickets.created</span> حدث بعينه ·
        <span class="mono ltr">projects.*</span> كل أحداث وحدة ·
        <span class="mono ltr">*.status</span> كل تحولات الحالة.<br>
        <b>٣) تحقّق من التوقيع</b> — كل طلب موقّع HMAC-SHA256 بسرّ الاشتراك.
    </div>

    <h4>شكل الحمولة (POST · JSON)</h4>
    <pre class="tc-pre mono ltr">{
  "event":     "tickets.status",
  "module":    "tickets",
  "label":     "التذاكر",
  "record_id": "9d8b...",
  "display":   "تذكرة العميل",
  "status_to": "تم الحل",
  "by":        "اسم المنفّذ",
  "at":        "2026-07-31T20:00:00Z",
  "data":      { "subject": "...", "priority": "عاجلة", ... }
}</pre>
    <div class="sub">الترويسات: <span class="mono ltr">X-Hub-Event</span> ·
        <span class="mono ltr">X-Hub-Event-Id</span> (لمنع التكرار عندك) ·
        <span class="mono ltr">X-Hub-Signature</span> (توقيع HMAC).</div>

    <h4>تحقّق التوقيع في n8n (عقدة Code)</h4>
    <pre class="tc-pre mono ltr">const crypto = require('crypto');
const raw  = JSON.stringify($json.body);
const mine = crypto.createHmac('sha256', 'سرّ_الاشتراك').update(raw).digest('hex');
// الترويسة تحمل البادئة sha256= — المقارنة بلا البادئة ترفض كل حمولة صحيحة
if ('sha256=' + mine !== $json.headers['x-hub-signature']) throw new Error('توقيع غير صالح');
return $input.all();</pre>
</section>

{{-- ═══ أين تنزل بياناتك ═══ --}}
<section id="g-in">
    <h3>➡ أين تنزل بيانات n8n لصالح أي قسم؟</h3>
    <div class="sub">
        الجواب في سطر: <b>كل قسمٍ في النظام له نقطة استقبال</b> على
        <span class="mono ltr">POST /api/v1/{مفتاح_القسم}</span> بمفتاح API.
        المفتاح يُنشأ من <a href="{{ route('settings.edit') }}">الإعدادات</a>،
        والكتابة تخضع لنفس الصلاحيات والنطاق والتحقق والموافقات — لا بابَ خلفياً.
    </div>
    <pre class="tc-pre mono ltr">POST https://hub.example.com/api/v1/tickets
Authorization: Bearer lyn_xxxxxxxx
Idempotency-Key: n8n-run-42        // يمنع الإنشاء المزدوج عند إعادة المحاولة
Content-Type: application/json

{ "subject": "شكوى من المتجر", "priority": "عاجلة", "clientId": "9d8b..." }</pre>
    <div class="sub">
        الاستجابة تعيد السجل المُنشأ بمعرّفه — احفظه في n8n لتتابعه لاحقاً بـ
        <span class="mono ltr">PUT /api/v1/tickets/{id}</span>.
    </div>

    <h4>خريطة الأقسام ومفاتيحها</h4>
    <ul class="tc-ports">
        @foreach ($inbound as $mk => $i)
            <li><b>{{ $i['label'] }}</b><span class="mono ltr">/api/v1/{{ $mk }}</span>
                <small>{{ $i['fields'] }} حقلاً@if ($i['required'])، الإلزاميّ: <span class="mono ltr">{{ implode(', ', $i['required']) }}</span>@endif</small></li>
        @endforeach
    </ul>
</section>

{{-- ═══ المقاييس الزمنية ═══ --}}
<section id="g-num">
    <h3>📈 الأرقام المتحرّكة (مقاييس زمنية)</h3>
    <div class="sub">
        بعض الأرقام لا تُنشئ سجلاً بل <b>تتغيّر عليه</b>: المتابعون، الإعجابات، التحميلات،
        التقييم، المشاهدات. لو كُتبت في حقلٍ عادي لدهس كلُّ تحديثٍ ما قبله فلا تبقى ذاكرةٌ
        للنمو. لذلك لها نقطة استقبالٍ خاصة تحفظ <b>سلسلةً زمنية</b>:
    </div>
    <pre class="tc-pre mono ltr">POST https://hub.example.com/api/v1/metrics
Authorization: Bearer lyn_xxxxxxxx
Content-Type: application/json

{ "points": [
  { "module": "social", "record_id": "9d8b...", "metric": "followers", "value": 12480,
    "at": "2026-07-31T08:00:00Z", "source": "n8n" },
  { "module": "posts",  "record_id": "7a1c...", "metric": "likes",     "value": 342 },
  { "module": "apps",   "record_id": "3f60...", "metric": "downloads", "value": 51200 }
] }</pre>
    <div class="sub">
        حتى ٥٠٠ نقطة في الدفعة. النقطة تُعرَّف بـ<span class="mono ltr">(module, record_id, metric, at)</span>
        — فإعادة الدفع <b>تُحدِّث ولا تكرّر</b>، ولا حاجة لـ<span class="mono ltr">Idempotency-Key</span> هنا.
        وكل نقطةٍ تمرّ بصلاحية تعديل وحدتها وبنطاق رؤيتك: لا تُسجَّل قياساتٌ على سجلٍ لا تراه.
    </div>

    <h4>المقاييس المعروفة (وأين تُعرَض)</h4>
    <div class="tblwrap"><table class="tbl">
        <thead><tr><th>القسم</th><th>المقاييس</th><th>تُقرأ في</th></tr></thead>
        <tbody>
            <tr><td><b>السوشال ميديا</b> <span class="mono ltr sub">social</span></td>
                <td class="mono ltr">followers, reach, impressions, engagement</td>
                <td class="sub">تحليلات السوشال · صفحة الحساب</td></tr>
            <tr><td><b>منشورات ومشاهدات</b> <span class="mono ltr sub">posts</span></td>
                <td class="mono ltr">likes, comments, shares, saves, views, reach, impr, clicks</td>
                <td class="sub">تحليلات السوشال · صفحة المنشور</td></tr>
            <tr><td><b>التطبيقات</b> <span class="mono ltr sub">apps</span></td>
                <td class="mono ltr">downloads, rating, reviews, installs, crashes, dau</td>
                <td class="sub">مركز التطبيق · جودة التطبيقات</td></tr>
            <tr><td class="sub" colspan="3">وأي مقياسٍ آخر تختاره على أي وحدة — الاسم حرٌّ والقراءة عامة عبر
                <span class="mono ltr">GET /api/v1/metrics/{module}/{id}?metric=&days=</span></td></tr>
        </tbody>
    </table></div>
    <div class="sub">
        <b>وبلا n8n أيضاً:</b> أمر <span class="mono ltr">php artisan hub:metrics-snapshot</span> يلتقط
        القيم الحالية من حقول السجلات يومياً فتُبنى السلسلة من نفسها — والتعديل اليدوي لأي
        حقلٍ مقيس يُسجَّل نقطةً فوراً. فلا تبدأ من فراغ.
    </div>
</section>

{{-- ═══ كتالوج الأحداث ═══ --}}
<section id="g-cat">
    <h3>📡 كتالوج الأحداث الصادرة</h3>
    <div class="sub">
        مولَّدٌ من سجل الوحدات لا مكتوبٌ باليد — فلا يتقادم.
        لكل وحدة ثلاثة أحداث بدائية، ولبعضها <b>أحداث أعمال دلالية</b> أدقّ من مطابقة نص الحالة.
    </div>
    <ul class="tc-ports">
        @foreach ($events as $mk => $e)
            <li><b>{{ $e['label'] }}</b><span class="mono ltr">{{ implode(' · ', $e['basic']) }}</span>
                @if ($e['semantic'])<small>@foreach ($e['semantic'] as $s)<span class="bdg ok mono ltr">{{ $s }}</span> @endforeach</small>@endif</li>
        @endforeach
    </ul>
</section>

{{-- ═══ أودو ═══ --}}
<section id="g-odoo">
    <h3>🧩 أودو: ماذا يقرأ وأين يظهر</h3>
    <div class="sub">
        <b>الإعداد:</b> الاتصال الافتراضي (الرابط والقاعدة والمستخدم والمفتاح) في
        <a href="{{ route('settings.edit') }}">الإعدادات</a> — والمفتاح <b>مقنّع ومشفّر</b>، ومعه زر «اختبار الاتصال».
        وخوادمُ إضافية — لمشاريعَ لها أودو خاص — مع <b>الدليل التفصيلي خطوةً خطوة</b> وقنواتِ البيع
        (ترنديول، أمازون، نون، المتجر) في <a href="{{ route('integrations.odoo') }}">خوادم أودو</a>.<br>
        <b>الآلية:</b> JSON-RPC مباشرٌ بلا أي اعتماديات، كل الاستدعاءات <span class="mono ltr">search_read</span> —
        <b>قراءة فقط</b>: لا يكتب الهَب في محاسبتك ولا يُنشئ فيها شيئاً أبداً.<br>
        <b>الكاش:</b> ١٠ دقائق لكل سجل، وزرّ تحديثٍ فوري على البطاقة.
    </div>
    <div class="tblwrap"><table class="tbl">
        <thead><tr><th>الوحدة</th><th>ما الذي يُقرأ من أودو</th><th>أين تراه</th></tr></thead>
        <tbody>
        @foreach ($odooMods as $mk => $what)
            <tr>
                <td><b>{{ hub_mod($mk)['label'] ?? $mk }}</b></td>
                <td class="sub">{{ $what }}</td>
                <td class="mono ltr">/m/{{ $mk }}/{id}</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    <div class="sub">
        <b>المطابقة عبر n8n:</b> حقول <span class="mono ltr">odooId</span> في
        <b>المالية</b> و<b>دليل الحسابات</b> و<b>قيود اليومية</b> تحفظ معرّف السجل المقابل في أودو —
        فيستطيع n8n مزامنة الاتجاهين بلا لبس.
    </div>
</section>
</div>
</div>
@endsection
