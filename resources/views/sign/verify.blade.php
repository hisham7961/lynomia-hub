<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>التحقق من مستند</title>
@include('partials.standalone_head')</head>
<body class="pagecenter">
<main class="wq-check">
    <section class="wq-ask"><h1>التحقق من مستند</h1>
        <p>أدخل رمز التحقق المطبوع على الوثيقة.</p>
        <form method="POST" action="{{ route('sign.verify') }}">
            @csrf
            <input class="inp ltr" name="code" value="{{ $code }}" placeholder="LYN-XXXX-XXXX" aria-label="رمز التحقق" data-wq-code>
            <button class="btn p">تحقق</button>
        </form>
        @if ($throttled)<p class="wq-say bad" role="alert">محاولات كثيرة — انتظر دقيقة</p>
        @elseif ($code !== '' && ! $found)<p class="wq-say bad" role="alert">❌ لا مستند بهذا الرمز — تحقق من كتابته، أو فالوثيقة ليست صادرة عنا</p>@endif
    </section>
    @if (! $throttled && $code !== '' && $found)
    <article class="wq-sheet">
        <header><h2>{{ $found->title }}</h2><span class="mono ltr">{{ $found->verify_code ?? $code }}</span></header>
        <p class="wq-say ok">✅ مستند أصلي مسجّل لدينا</p>
        <dl class="wq-facts">
            <div><dt>الحالة</dt><dd><span class="bdg {{ $found->status === 'وُقّع' ? 'ok' : ($found->status === 'رُفض' ? 'bad' : 'wn') }}">{{ $found->status }}</span></dd></div>
            @if ($found->signed_at)
                <div><dt>الموقّع</dt><dd>{{ $found->signer_name }}</dd></div>
                <div><dt>وقت التوقيع</dt><dd class="mono">{{ $found->signed_at->format('Y-m-d H:i') }}</dd></div>
            @endif
            {{-- الرأسُ المخزَّن كان يُعرض بلا إعادةِ حساب: رقمٌ يُطمئن ولا يفحص --}}
            @if ($verdict['checked'] ?? false)
                <div><dt>فحصُ السلسلة</dt><dd>@if ($verdict['ok'])<b class="ok">✅ السلسلة سليمة</b>@else<b class="late">⛔ السلسلة مكسورة</b> — تواصل مع الجهة المُصدِرة@endif</dd></div>
            @endif
        </dl>
        @if (($signers ?? collect())->count() > 1 || (($signers ?? collect())->count() === 1 && ! $found->signer_name))
            <ul class="wq-sign">@foreach ($signers as $s)<li class="ok"><i aria-hidden="true">✓</i><span><b>{{ $s->name }}</b><small>وقّع <bdi class="mono">{{ $s->signed_at?->format('Y-m-d H:i') }}</bdi></small></span></li>@endforeach</ul>
        @endif
        <div class="wq-hash"><small>بصمة الوثيقة</small><code class="ltr">{{ $found->doc_hash }}</code>
            @if ($found->evidence_hash)<small>رأس سلسلة الأدلة</small><code class="ltr">{{ $found->evidence_hash }}</code>@endif</div>
        <p class="wq-nil">قارن البصمة مع المطبوعة على نسختك — تطابقها يثبت أن النص لم يُمسّ.</p>
        @if ($qr ?? null)<div class="wq-qr"><span>{!! $qr !!}</span><p>رمز تحققٍ سريع — اطبعه مع نسختك</p></div>@endif
        @if ($found->status === 'وُقّع')<span class="apstamp ok">أصلي</span>@endif
    </article>
    @endif
</main>
</body>
</html>
