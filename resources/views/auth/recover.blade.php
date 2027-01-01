<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>استرداد الحساب — {{ setting('app.name', config('app.name')) }}</title>
@include('partials.standalone_head')
@if ($brand = hub_brand_css())<style>{!! $brand !!}</style>@endif
</head>
<body class="loginbg">
@include('lds.thread')
<div class="logincard">
    @if ($logo = setting('app.logo'))<img src="{{ asset('storage/' . $logo) }}" alt="" class="lg-logo">
    @else<div class="loginmark">🔐</div>@endif
    <h1>استرداد حسابك</h1>
    @if ($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif
    @if ($r === null)
        <p class="sub">هذا الرابط انتهى أو استُعمل أو أُوقف. إن كنت ما زلت لا تدخل فاطلب من مسؤول النظام استرداداً جديداً.</p>
    @elseif ($secret === null)
        <p class="sub">الرابط صحيح، ولا يعمل قبل {{ $r->works_at->format('Y-m-d H:i') }}. افتحه بعدها. إن لم تطلب هذا فأوقفه من الرسالة الأولى.</p>
    @else
        <p class="sub">١) افتح تطبيق المصادقة على هاتفك الجديد، ثم «إدخال مفتاح يدوياً»:</p>
        <div class="mono ltr pf-code">{{ $secret }}</div>
        <details class="sub"><summary>أو انسخ رابط otpauth</summary><div class="mono ltr">{{ $uri }}</div></details>
        <form method="POST" action="{{ route('recover.finish', $token) }}">
            @csrf
            <label for="lg-1">٢) كلمة مرورك الحالية</label>
            <input id="lg-1" class="inp" type="password" name="password" autocomplete="current-password" required>
            <label for="lg-2">٣) الرمز الظاهر الآن في التطبيق</label>
            <input id="lg-2" class="inp ltr" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
            <button class="btn p full" type="submit">فعّل التحقق بخطوتين</button>
        </form>
        @if (\App\Http\Controllers\Web\PasswordResetController::enabled())<p class="sub">نسيت كلمتك أيضاً؟ <a href="{{ route('password.request') }}">استعدها أولاً</a>، ثم عد إلى هذا الرابط.</p>@endif
    @endif
    <p class="lg-alt"><a href="{{ route('login') }}">العودة إلى تسجيل الدخول</a></p>
</div>
</body>
</html>
