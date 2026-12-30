@extends('layouts.app')
@section('title', 'مركز Webhooks')
@section('content')
<div class="hero">
    <div>
        <h2>🪝 مركز Webhooks</h2>
        <div class="sub">أحداثُ النظام تُبثّ إلى n8n أو Zapier أو خادمك بطلب POST موقّع</div>
    </div>
</div>

{{-- البثّ: من النظام إلى كلِّ مستقبِل، والسلكُ يقول آخرَ ما جرى عليه --}}
<section class="tc-links tc-cast">
    <h3>الاشتراكات</h3>
    @forelse ($hooks as $h)
        @php $pz = $h->paused_until && $h->paused_until->isFuture(); @endphp
        <article class="{{ ! $h->active ? 't-g off' : ($pz ? 't-wn off' : ($h->last_at ? ($h->last_ok ? 't-ok' : 't-bad') : 't-g')) }}">
            <div class="from"><b>أحداث النظام</b><small class="mono ltr">{{ \Illuminate\Support\Str::limit($h->events, 40) }}</small></div>
            <div class="cable"><span>
                @if ($pz)<span class="bdg wn">⏸ موقوف حتى {{ $h->paused_until->format('H:i') }}</span>
                @else<span class="bdg {{ $h->active ? 'ok' : '' }}">{{ $h->active ? 'مفعّل' : 'معطّل' }}</span>@endif</span></div>
            <div class="to"><b>{{ $h->name }}</b><small class="mono ltr">{{ \Illuminate\Support\Str::limit($h->url, 55) }}</small></div>
            <p>
                @if ($h->last_at)
                    آخر إرسال {{ $h->last_ok ? 'نجح' : 'فشل' }} {{ $h->last_at->diffForHumans() }} · {{ $h->runs }} إرسال
                @else لم يُرسل بعد @endif
                @if ($h->fail_streak) <span class="bdg bad">{{ $h->fail_streak }} فشل متتالٍ</span>@endif
            </p>
            <div class="crow">
                <a class="btn ghost xs" href="{{ route('webhooks.log', $h->id) }}">📜 السجل ({{ $h->deliveries_count }})</a>
                <form class="inline" method="POST" action="{{ route('webhooks.test', $h->id) }}">@csrf<button class="btn ghost xs">🧪 اختبار</button></form>
                <form class="inline" method="POST" action="{{ route('webhooks.toggle', $h->id) }}">@csrf<button class="btn ghost xs">{{ $h->active ? '⏸ تعطيل' : '▶️ تفعيل' }}</button></form>
                <form class="inline" method="POST" action="{{ route('webhooks.destroy', $h->id) }}" data-confirm="حذف الاشتراك وكل سجل محاولاته؟">@csrf @method('DELETE')<button class="btn ghost xs danger" aria-label="حذف الاشتراك" title="حذف الاشتراك">🗑</button></form>
            </div>
            <details class="edit"><summary class="btn ghost xs">••••••• كشف السر</summary><code class="mono ltr">{{ $h->secret }}</code></details>
        </article>
    @empty
        <p class="tc-none">لا اشتراكات بعد — أنشئ أول اشتراك من النموذج أدناه.</p>
    @endforelse
</section>

<section class="tc-form">
    <h3>اشتراك جديد</h3>
    <form method="POST" action="{{ route('webhooks.store') }}">
        @csrf
        <label>الاسم<input class="inp" name="name" value="{{ old('name') }}" required maxlength="120" placeholder="n8n — أتمتة التذاكر"></label>
        <label>رابط الاستقبال (URL)<input class="inp ltr" name="url" value="{{ old('url') }}" required maxlength="500" placeholder="https://n8n.example.com/webhook/abc" dir="ltr"></label>
        <label>الأحداث<input class="inp ltr" name="events" value="{{ old('events', '*') }}" required dir="ltr" placeholder="tickets.created, projects.*, *.status"></label>
        <button class="btn p">إنشاء الاشتراك</button>
        <p class="sub">صيغ مقبولة: <span class="mono ltr">*</span> كل شيء، <span class="mono ltr">tickets.created</span>، <span class="mono ltr">projects.*</span>، <span class="mono ltr">*.status</span>. الأحداث <span class="mono ltr">created</span> و<span class="mono ltr">updated</span> و<span class="mono ltr">status</span>، ومفاتيح الوحدات في <a href="{{ route('integrations.guide') }}#g-cat">كتالوج الأحداث</a>.</p>
    </form>
</section>

<section class="tc-plain">
    <h3>ما يحمله كلُّ طلب</h3>
    <dl class="tc-srcs">
        <div><dt class="mono ltr">X-Hub-Event</dt><dd>اسم الحدث مثل <span class="mono ltr">tickets.created</span></dd></div>
        <div><dt class="mono ltr">X-Hub-Event-Id</dt><dd>معرف فريد — خزّنه وتجاهل المكرر</dd></div>
        <div><dt class="mono ltr">X-Hub-Signature</dt><dd class="mono ltr">sha256=hex(hmac_sha256(body, secret))</dd></div>
    </dl>
    <p class="sub">في n8n: عقدة Crypto بعملية HMAC-SHA256 على جسم الطلب الخام بالسر، وقارن الناتج بالترويسة.</p>
    <h3>والفاشلُ يُعاد تلقائياً <small>بعد ١٠ إخفاقات متتالية يوقف الاشتراك ساعةً ثم يستأنف</small></h3>
    <ol class="tc-way">@foreach (['١', '٥', '١٥', '٦٠', '١٨٠', '٧٢٠'] as $mn)<li><b>{{ $mn }} دقيقة</b></li>@endforeach</ol>
</section>
@endsection
