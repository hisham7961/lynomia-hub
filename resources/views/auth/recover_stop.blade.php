<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>إيقاف الاسترداد — {{ setting('app.name', config('app.name')) }}</title>
@include('partials.standalone_head')
@if ($brand = hub_brand_css())<style>{!! $brand !!}</style>@endif
</head>
<body class="loginbg">
@include('lds.thread')
<div class="logincard">
    @if ($logo = setting('app.logo'))<img src="{{ asset('storage/' . $logo) }}" alt="" class="lg-logo">
    @else<div class="loginmark">🔐</div>@endif
    <h1>إيقاف استرداد حسابك</h1>
    @if ($r === null)
        <p class="sub">لا يوجد استردادٌ مفتوح بهذا الرابط: اكتمل أو أُوقف أو انتهت مهلته.</p>
    @else
        <p class="sub">فُتح استردادٌ لحسابك يوم {{ $r->created_at->format('Y-m-d H:i') }}. إن لم تطلبه فأوقفه: يعود حسابك كما كان، ويبقى التحقق بخطوتين على هاتفك.</p>
        <form method="POST" action="{{ route('recover.stop.do', $token) }}">@csrf<button class="btn p full" type="submit">أوقف الاسترداد</button></form>
    @endif
    <p class="lg-alt"><a href="{{ route('login') }}">العودة إلى تسجيل الدخول</a></p>
</div>
</body>
</html>
