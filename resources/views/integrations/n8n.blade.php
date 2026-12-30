@extends('layouts.app')
@section('title', 'n8n — سير العمل')
@section('content')
<div class="hero">
    <div>
        <h2>🔗 n8n — محرّك سير العمل</h2>
        <div class="sub">
            خدمةٌ منفصلة على خادمك، وجسرٌ معها في الاتجاهين
        </div>
    </div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('integrations.index') }}">↪ مركز التكاملات</a>
</div>

{{-- ═ الجسر: ضفّتان وخطّان، والخطُّ مقطوعٌ ما لم يُحفظ رابط ═ --}}
<section class="tc-bridge {{ $url ? 't-ok' : 't-wn cutoff' }}">
    <div class="bank"><b>النظام</b><small>أحداثٌ ونقاطُ استقبال</small></div>
    <div class="ways">
        <p class="out"><b>النظام إلى n8n</b> حدثٌ يُشغّل سير عمل. في n8n ابدأ بـ<b>Webhook node</b> وانسخ رابطه، ثم أضِف اشتراكاً له في <a href="{{ route('webhooks.index') }}">Webhooks الصادرة</a>.</p>
        <span class="tc-lamp">{{ $url ? 'موصول' : 'غير موصول' }}</span>
        <p class="back"><b>n8n إلى النظام</b> سيرُ عملٍ يُدخِل بيانات. أنشئ نقطةً في <a href="{{ route('hooks.index') }}">الويبهوك الوارد</a>، ثم أرسل إليها من عقدة <b>HTTP Request</b> بترويسة <span class="mono ltr">X-Hub-Signature</span>.</p>
    </div>
    <div class="bank far"><b>n8n</b>
        @if ($url)<small class="mono ltr">{{ $url }}</small><small>المفتاح: {{ $hasKey ? 'محفوظ (مشفَّر)' : 'غير محفوظ' }}</small>
            <a class="btn sm ltr" href="{{ $url }}" target="_blank" rel="noopener">↗ افتح لوحة n8n</a>
        @else<small>نصّبه على خادمك ثم ضع رابطه أدناه</small>@endif</div>
</section>

{{-- ═ الربط ═ --}}
<section class="tc-form">
    <h3>ربط المثيل</h3>
    <form method="POST" action="{{ route('integrations.n8n.save') }}">
        @csrf
        <label>رابط مثيل n8n<input class="inp ltr" name="url" value="{{ old('url', $url) }}" maxlength="300" dir="ltr" placeholder="https://n8n.yourdomain.com"></label>
        <label>مفتاح n8n API <span class="sub">(اختياري — للحالة، يُخزَّن مشفَّراً؛ اتركه فارغاً للإبقاء على المخزون)</span>
            <input class="inp ltr" type="password" name="key" value="" maxlength="500" dir="ltr" placeholder="{{ $hasKey ? '•••••• (محفوظ)' : 'n8n_api_...' }}"></label>
        <button class="btn p">حفظ الربط</button>
    </form>
    @error('url')<div class="ferr">{{ $message }}</div>@enderror

    {{-- (WP-9.4 · §7.10) فاحصُ اتصالٍ — لم يكن له فاحصٌ قطّ: يُحفظ الرابطُ ثم
         يُفتح في لسانٍ جديد ليُعرف إن كان المثيلُ حيّاً. الفحصُ يمرّ بحارس
         الطلبات الصادرة، ويقول الرمزَ والزمنَ ورسالةً مطموسة. --}}
    <form method="POST" action="{{ route('integrations.n8n.test') }}">
        @csrf<button class="btn sm" @disabled(! $url)>🔌 اختبر الاتصال الآن</button>
        @if (! $url)<span class="sub">— احفظ الرابطَ أولاً</span>@endif
    </form>
</section>

{{-- ═ كيف أنصّبه؟ — الخطوات أمامك لا في ملفٍ على الخادم ═ --}}
<section class="tc-manual">
    <details @if (! $url) open @endif>
        <summary>كيف أنصّب n8n على خادمي؟ — الخطوات الكاملة</summary>
        <div>
            <p class="need">
                <b>شرطٌ أساسي:</b> n8n خدمةُ <b>Node.js</b> مستقلّة — لا صفحةٌ في هذا النظام ولا كود PHP.
                يحتاج خادماً يشغّل <b>Docker</b> (VPS/خادم مخصّص بصلاحية <span class="mono ltr">root</span>).
                على استضافة PHP المشتركة (cPanel) <b>لا يعمل</b> — استعمل حينها
                <a href="{{ route('hooks.index') }}">الويبهوك الوارد</a> و<a href="{{ route('webhooks.index') }}">الصادر</a> بدلاً منه.
            </p>

            <b>١) على الخادم (VPS بصلاحية root)</b> — إن لم يكن Docker مثبَّتاً:
            <pre class="tc-pre mono ltr">curl -fsSL https://get.docker.com | sh</pre>

            <b>٢) شغّل n8n من المستودع</b> (ملفات Docker Compose جاهزة مع PostgreSQL):
            <pre class="tc-pre mono ltr">cd deploy/n8n
cp .env.example .env
nano .env          # املأ: N8N_HOST ، N8N_ENCRYPTION_KEY ، POSTGRES_PASSWORD
docker compose up -d</pre>

            <b>٣) وجّه نطاقاً فرعيّاً إليه</b> — n8n يستمع على <span class="mono ltr">127.0.0.1:5678</span> (لا يُكشف علناً).
            في DNS وجّه <span class="mono ltr">n8n.yourdomain.com</span> لخادمك، ثم في reverse proxy (Caddy مثالاً):
            <pre class="tc-pre mono ltr">n8n.yourdomain.com {
    reverse_proxy 127.0.0.1:5678
}</pre>

            <b>٤) أنشئ حساب المالك</b> بفتح <span class="mono ltr">https://n8n.yourdomain.com</span> أول مرة،
            ثم انسخ الرابط والصقه في <b>«ربط المثيل»</b> أدناه. تمّ.

            <div class="sub">📖 التفاصيل الكاملة (التحديث، النسخ الاحتياطي، ربط الاتجاهين) في <span class="mono ltr">deploy/n8n/README.md</span>.</div>
        </div>
    </details>
</section>

@endsection
