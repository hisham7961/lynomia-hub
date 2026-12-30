<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>رمز التحقق — {{ setting('app.name', config('app.name')) }}</title>
@include('partials.standalone_head')
</head>
<body class="loginbg">
@include('lds.thread')
<div class="logincard">
    <ol class="lg-steps" aria-label="الخطوات"><li class="done">كلمة المرور</li><li class="on" aria-current="step">رمز التحقّق</li></ol>
    <h1>🔐 رمز التحقق</h1>
    <p class="sub">أدخل الرمز من تطبيق المصادقة في جوالك</p>
    @if ($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif
    <form method="POST" action="{{ route('login.otp.verify') }}">
        @csrf
        <label for="lg-0">الرمز المكوّن من ٦ أرقام</label>
        <input id="lg-0" class="inp ltr lg-code" type="text" name="code"
               inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="one-time-code" required autofocus>
        <button class="btn p full" type="submit">تحقق ودخول</button>
    </form>
    <p class="lg-alt"><a href="{{ route('login') }}">→ عودة لتسجيل الدخول</a></p>
</div>
</body>
</html>
