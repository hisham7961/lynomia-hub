<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>استعادة كلمة المرور — {{ setting('app.name', config('app.name')) }}</title>
@include('partials.standalone_head')
@if ($brand = hub_brand_css())<style>{!! $brand !!}</style>@endif
</head>
<body class="loginbg">
@include('lds.thread')
<div class="logincard">
    @if ($logo = setting('app.logo'))<img src="{{ asset('storage/' . $logo) }}" alt="" class="lg-logo">
    @else<div class="loginmark">🔑</div>@endif
    <ol class="lg-steps" aria-label="الخطوات"><li class="on" aria-current="step">بريدك</li><li class="">كلمة جديدة</li><li class="">الدخول</li></ol>
    <h1>نسيت كلمة المرور؟</h1>
    <p class="sub">اكتب بريدك المسجَّل وسنرسل إليه رابطاً لوضع كلمةٍ جديدة</p>

    @if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
    @if ($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif

    <form method="POST" action="{{ route('password.email') }}">
        @csrf
        <label for="lg-0">البريد الإلكتروني</label>
        <input id="lg-0" class="inp" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required autofocus>
        <button class="btn p full" type="submit">أرسل رابط الاستعادة</button>
    </form>
    <p class="lg-alt"><a href="{{ route('login') }}">العودة إلى تسجيل الدخول</a></p>
</div>
</body>
</html>
