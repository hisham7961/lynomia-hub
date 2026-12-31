@extends('layouts.app')
@section('title', 'خوادم أودو')
@section('content')
<div class="hero">
    <div>
        <h2>🧩 خوادم أودو</h2>
        <div class="sub">
            قراءةٌ فقط، لا كتابة محاسبية إطلاقاً — الافتراضي وخوادمُ المشاريع الخاصة
        </div>
    </div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('integrations.index') }}">↪ مركز التكاملات</a>
</div>

{{-- ═ الخوادم: كلُّ خادمٍ يصبّ في الهَب باتجاهٍ واحد ═ --}}
@php $dflt = \App\Support\Ops\Odoo::for(null); @endphp
<section class="tc-links tc-oneway">
    <h3>الخوادم <small>السهمُ باتجاهٍ واحد: من أودو إلى الهَب</small></h3>
    @include('integrations.odoo_connection', ['id' => 'default', 'c' => $default])
    @forelse ($rows as $c)
        @include('integrations.odoo_connection', ['id' => $c->id, 'c' => $c])
    @empty
        <p class="tc-none">لا خوادم إضافية — كل المشاريع على الاتصال الافتراضي. أضف خادماً أدناه إن كان لمشروعٍ أودو خاص.</p>
    @endforelse
</section>

@include('partials.odoo_sources')

<div class="tc-pair">
    {{-- ═ الاتصال الافتراضي — إدارته هنا لا في شاشةٍ أخرى ═ --}}
    @php $was = fn (string $field, $value = null) => old('_form') === 'default' ? old($field) : $value; $back = old('_form') === 'default' && $errors->any(); @endphp
    <section class="tc-form" id="dflt">
        <h3>الاتصال الافتراضي <small>المفاتيحُ نفسُها في شاشة الإعدادات — البابان يكتبان الشيءَ ذاته</small></h3>
        @error('odoo')<div class="ferr">{{ $message }}</div>@enderror
        <form method="POST" action="{{ route('integrations.odoo.defaults') }}">
            @csrf
            <input type="hidden" name="_form" value="default">
            @if ($back)<div class="ferr">{{ $errors->first() }}</div>@endif
            <label>رابط الخادم<input class="inp ltr" name="url" value="{{ $was('url', $dflt->host()) }}" required maxlength="300" dir="ltr" placeholder="https://mycompany.odoo.com"></label>
            <label>اسم القاعدة<input class="inp ltr" name="db" value="{{ $was('db', $dflt->database()) }}" required maxlength="120" dir="ltr"></label>
            <label>بريد مستخدم القراءة<input class="inp ltr" name="username" value="{{ $was('username', $dflt->account()) }}" required maxlength="200" dir="ltr" placeholder="readonly@mycompany.com"></label>
            <label>مفتاح API <span class="sub">(اتركه فارغاً للإبقاء على المخزون، ويلزم إن بدّلت الخادم)</span>
                <input class="inp ltr" type="password" name="key" value="" maxlength="500" dir="ltr" placeholder="••••" autocomplete="new-password"></label>
            @include('integrations.odoo_details', ['c' => $default])
            <button class="btn">حفظ الافتراضي</button>
        </form>
        <form method="POST" action="{{ route('settings.odoo.test') }}">@csrf
            <button class="btn ghost xs">🔌 اختبار الاتصال الافتراضي</button></form>
    </section>

    {{-- ═ إضافة اتصال ═ --}}
    @php $was = fn (string $field, $value = null) => old('_form') === 'new' ? old($field) : $value; $back = old('_form') === 'new' && $errors->any(); @endphp
    <section class="tc-form">
        <h3>خادم أودو جديد</h3>
        <form method="POST" action="{{ route('integrations.odoo.store') }}">
            @csrf
            <input type="hidden" name="_form" value="new">
            @if ($back)<div class="ferr">{{ $errors->first() }}</div>@endif
            <label>الاسم<input class="inp" name="name" value="{{ $was('name') }}" required maxlength="120" placeholder="أودو متجر كذا"></label>
            <label>رابط الخادم<input class="inp ltr" name="url" value="{{ $was('url') }}" required maxlength="300" dir="ltr" placeholder="https://mycompany.odoo.com"></label>
            <label>اسم القاعدة<input class="inp ltr" name="db" value="{{ $was('db') }}" required maxlength="120" dir="ltr" placeholder="mycompany"></label>
            <label>بريد مستخدم القراءة<input class="inp ltr" name="username" value="{{ $was('username') }}" required maxlength="200" dir="ltr" placeholder="readonly@mycompany.com"></label>
            <label>مفتاح API<input class="inp ltr" type="password" name="key" required maxlength="500" dir="ltr" autocomplete="new-password"></label>
            <label>ملاحظات<input class="inp" name="notes" value="{{ $was('notes') }}" maxlength="2000" placeholder="أودو مشروع كذا — نسخة 17"></label>
            @include('integrations.odoo_details', ['c' => null])
            <button class="btn">إضافة الاتصال</button>
        </form>
    </section>
</div>

    {{-- ═ المشاريع المرتبطة — خريطة المزيج التشغيلية ═ --}}
<section class="tc-plain">
    <h3>أيُّ مشروعٍ على أيّ خادم؟</h3>
    @if (! $linked->count())
        <p class="tc-none">لا مشروع اختار خادماً بعد — الكلُّ على الافتراضي. الاختيار من شاشة «تخصيص أودو» في كل مشروع.</p>
    @else
        <ul class="tc-pairs">
            @foreach ($linked as $lp)
                <li><a href="{{ route('m.show', ['projects', $lp->id]) }}">{{ $lp->name }}</a><i aria-hidden="true"></i><b>{{ $lp->connName }}</b><small>{{ $lp->chCount }} قناة</small><a class="btn ghost xs" href="{{ route('odoo.project', $lp->id) }}">⚙️ تخصيص</a></li>
            @endforeach
        </ul>
    @endif
</section>

<section class="tc-plain">
    <h3>أين يرتبط أودو بالنظام؟ <small>بطاقةٌ في صفحة السجل، أرقامُها حيّة بكاش ١٠ دقائق</small></h3>
    <dl class="tc-srcs">
        @foreach ($odooMods as $mk => $what)
            <div><dt>{{ hub_mod($mk)['label'] ?? $mk }}</dt><dd>{{ $what }}</dd><dd><a class="mono ltr" href="{{ route('m.index', $mk) }}">/m/{{ $mk }}/{id}</a></dd></div>
        @endforeach
    </dl>
    <p class="sub">وللمشاريع فوقها قنواتُ البيع (ترنديول، أمازون، نون، المتجر…) من شاشة «تخصيص أودو».
        والحقول <span class="mono ltr">odooId</span> موجودة أيضاً في المالية ودليل الحسابات وقيود اليومية
        لحفظ معرّف السجل المقابل في أودو عند المطابقة اليدوية أو عبر n8n.</p>
</section>

{{-- ═ الدليل التفصيلي: طريقة الربط خطوةً خطوة ═ --}}
<section class="tc-manual">
    <h3>طريقة الربط، خطوةً خطوة</h3>

    <details><summary>١) أنشئ مستخدمَ قراءةٍ مخصصاً في أودو — ولماذا لا حسابَ المدير</summary>
        <div>
            في أودو: الإعدادات ← المستخدمون ← جديد. أعطه صلاحيات <b>قراءةٍ</b> على المبيعات والمحاسبة وجهات الاتصال فقط.
            صلاحياتُ هذا الحساب هي <b>سقفُ ما يراه الهَب</b> — وحسابُ المدير يمنح النظامَ أكثر مما يحتاج بكثير،
            ومفتاحُه مخزَّنٌ هنا، فتسريبُ القاعدة يسرّب صلاحياتِه كلَّها. عند الاشتباه أبطِل المفتاح <b>من أودو نفسه</b> لا من هنا.
        </div>
    </details>

    <details><summary>٢) ولّد مفتاح API من إعدادات أمان الحساب</summary>
        <div>
            ادخل بحساب مستخدم القراءة ← صورة الحساب ← تفضيلاتي ← أمان الحساب ←
            <span class="mono ltr">API Keys</span> ← مفتاح جديد. يُعرض <b>مرةً واحدة</b> — انسخه فوراً.
            هذا المفتاح هو ما يوضع في حقل «مفتاح API» هنا، لا كلمةُ مرور الحساب.
        </div>
    </details>

    <details><summary>٣) الرابط واسم القاعدة</summary>
        <div>
            الرابط جذرُ خادمك بلا مسارات: <span class="mono ltr">https://mycompany.odoo.com</span> (سحابة أودو)
            أو عنوانُ خادمك الذاتي. اسمُ القاعدة على Odoo.sh والسحابة هو غالباً اسمُ النطاق الفرعي،
            وعلى الخادم الذاتي تجده في شاشة اختيار القاعدة أو من مديرك.
            إن كان أودو خلف وكيلٍ (proxy) فتأكد أن مسارَ البروتوكول المختار مسموحٌ فيه: <span class="mono ltr">/jsonrpc</span>، أو <span class="mono ltr">/json/2</span> و<span class="mono ltr">/web/version</span> لـJSON-2.
        </div>
    </details>

    <details><summary>أيُّ بروتوكولٍ تختار؟ وماذا لو كان الخادمُ داخل شبكتك؟</summary>
        <div>
            <b>JSON-RPC</b> يعمل على الإصدارات القائمة كلِّها. ومن أودو 19 اختر <b>JSON-2</b>: القديمُ في طريقه إلى الإزالة عند أودو. القراءةُ نفسُها والأرقامُ نفسُها على الاثنين.<br>
            وخادمٌ على شبكةٍ خاصة (Tailscale مثلاً) لا يُنادى حتى تأذن بوجهته: علّم «الخادمُ داخل شبكةٍ خاصة» عند الحفظ، ثم راجع المضيفَ والمنفذَ والعناوينَ وائذن بها لهذا الاتصال وحدَه.
            وإن كانت شهادتُه من سلطة شركتك فالصقها مع الإذن: التحقّقُ من الشهادة لا يُعطَّل.
        </div>
    </details>

    <details><summary>٤) أضف الاتصال واختبره</summary>
        <div>
            بعد الإضافة اضغط <b>🔌 اختبار</b>: النجاح يسجّل إصدار الخادم وتاريخَ آخر نجاح، والفشل يقول سببه بلسانٍ عربي.
            ويُسأل أودو معه: أيملك هذا المفتاحُ أن يكتب؟ فإن ملك ظهر التحذيرُ في بطاقته وفي مركز الأمن، ولا يتوقّف شيء.
            لا تربط مشروعاً بخادمٍ لم يخضرّ اختبارُه.
        </div>
    </details>

    <details><summary>٥) اقرن شريكَ كل مشروع</summary>
        <div>
            من صفحة المشروع (أو الشركة أو العميل) ← بطاقة «🟣 أودو» ← ابحث باسم الشريك في أودو واربط.
            بعدها تمتلئ البطاقة بمبيعاته وفواتيره وغيرِ المحصَّل — بكاش ١٠ دقائق.
        </div>
    </details>

    <details><summary>٦) خصّص قنوات البيع لكل مشروع — وكيف تعرف مميِّزَك الصحيح</summary>
        <div>
            من صفحة المشروع ← بطاقة «🛍 مبيعات القنوات» ← <b>تخصيص القنوات</b>. القاعدة:
            افتح أوامر بيعٍ من منصتين مختلفتين في أودو وانظر <b>ما الحقلُ الذي يفرّقهما</b>:<br>
            · إن اختلف <b>فريق البيع</b> (وهو ما تفعله موصلات المنصات غالباً) فالمميِّز «فريق بيع».<br>
            · إن كانت فواتيرُ كل منصةٍ في <b>دفترٍ</b> مستقل فالمميِّز «دفتر» — ويُحصي الفواتير المرحّلة لا الأوامر.<br>
            · إن كنت <b>توسم</b> أوامرَ كل منصةٍ بوسمها فالمميِّز «وسم».<br>
            · ومع Odoo Websites لكل متجرٍ <b>موقعُه</b> فالمميِّز «موقع».<br>
            الشاشةُ تعرض خياراتِ كل مميِّزٍ حيّةً من خادمك — جرّب وبدّل، فالقنواتُ تُحذف وتُعاد بلا أثر.
        </div>
    </details>

    <details><summary>٧) استكشاف الأخطاء</summary>
        <div>
            <table class="tbl">
                <thead><tr><th>العرَض</th><th>السبب الغالب</th><th>العلاج</th></tr></thead>
                <tbody>
                    <tr><td class="sub">تعذر الوصول (404/301)</td><td class="sub">الرابط ليس الجذر، أو الوكيل يحجب مسارَ البروتوكول، أو اختير JSON-2 لإصدارٍ قبل 19</td><td class="sub">اكتب الجذر بلا مسار، واسمح بـ/jsonrpc أو /json/2 في الوكيل، وراجع البروتوكول</td></tr>
                    <tr><td class="sub">فشل الدخول</td><td class="sub">اسم قاعدةٍ خاطئ، أو كلمةُ مرورٍ مكانَ مفتاح API</td><td class="sub">تحقق من القاعدة، وولّد مفتاح API لا كلمة المرور</td></tr>
                    <tr><td class="sub">Access Denied على موديل</td><td class="sub">مستخدم القراءة بلا صلاحيةٍ عليه</td><td class="sub">أعطه قراءةَ المبيعات/المحاسبة في أودو</td></tr>
                    <tr><td class="sub">قناة «تعذّر» والبقية تعمل</td><td class="sub">موديل المميِّز غائب (قاعدة بلا تطبيق مبيعات/مواقع)</td><td class="sub">بدّل المميِّز لما هو مثبّت في تلك القاعدة</td></tr>
                    <tr><td class="sub">رُفض الرابط عند الحفظ</td><td class="sub">http:// إلى خادمٍ على الإنترنت، أو خادمٌ داخل شبكةٍ بلا إذن</td><td class="sub">فعّل https على الخادم، أو علّم «الخادمُ داخل شبكةٍ خاصة» وائذن بوجهته</td></tr>
                    <tr><td class="sub">تعذّر فكُّ تشفير مفتاح أودو</td><td class="sub">تبدّل مفتاحُ التطبيق APP_KEY بعد حفظه</td><td class="sub">أعد إدخال مفتاح API في الاتصال</td></tr>
                </tbody>
            </table>
        </div>
    </details>
</section>
@endsection
