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
    @if ($errors->any())<div class="flash bad" role="alert">{{ $errors->first() }}</div>@endif
    <form method="POST" action="{{ route('login.otp.verify') }}">
        @csrf
        <label for="lg-0">الرمز المكوّن من ٦ أرقام</label>
        <input id="lg-0" class="inp ltr lg-code" type="text" name="code"
               inputmode="numeric" pattern="[0-9٠-٩۰-۹]*" maxlength="6" autocomplete="one-time-code" required @unless ($errors->has('recovery')) autofocus @endunless>
        <button class="btn p full" type="submit">تحقق ودخول</button>
    </form>
    @if ($spare)
        <details class="lg-spare" @if ($errors->has('recovery')) open @endif>
            <summary>ليس معي الهاتف</summary>
            <form method="POST" action="{{ route('login.otp.verify') }}">
                @csrf
                <label for="lg-1">رمز استرداد من قائمتك</label>
                <input id="lg-1" class="inp ltr lg-code" type="text" name="recovery" placeholder="XXXXX-XXXXX" maxlength="16"
                       autocomplete="off" autocapitalize="characters" spellcheck="false" required @if ($errors->has('recovery')) autofocus @endif>
                <button class="btn full" type="submit">دخول برمز الاسترداد</button>
            </form>
        </details>
    @else
        <p class="lg-alt">ليس معك الهاتف؟ اطلب من مسؤول النظام إطفاء التحقق بخطوتين من صفحة حسابك.</p>
    @endif
    <p class="lg-alt"><a href="{{ route('login') }}">→ عودة لتسجيل الدخول</a></p>
</div>
</body>
</html>
