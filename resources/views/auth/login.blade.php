<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>تسجيل الدخول — {{ setting('app.name', config('app.name')) }}</title>
@include('partials.standalone_head')
@if ($brand = hub_brand_css())<style>{!! $brand !!}</style>@endif
</head>
<body class="loginbg">
@include('lds.thread')
<div class="logincard">
    @if ($logo = setting('app.logo'))<img src="{{ asset('storage/' . $logo) }}" alt="" class="lg-logo">
    @else<div class="loginmark">@include('lds.mark')</div>@endif
    <h1>{{ setting('app.name', 'Lynomia Business Hub') }}</h1>
    <p class="sub">نظام إدارة الأعمال الموحّد</p>
    @if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
    @if ($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif
    <form method="POST" action="{{ route('login.attempt') }}">
        @csrf
        <label for="lg-email">البريد الإلكتروني</label>
        <input class="inp" id="lg-email" type="email" autocomplete="username" name="email" value="{{ old('email') }}" required autofocus>
        <label for="lg-pw">كلمة المرور</label>
        <input class="inp" id="lg-pw" type="password" autocomplete="current-password" name="password" required>
        <button class="btn p full" type="submit">دخول</button>
    </form>
    @if (\App\Http\Controllers\Web\PasswordResetController::enabled())
        <p class="lg-alt"><a href="{{ route('password.request') }}">نسيت كلمة المرور؟</a></p>
    @endif
    @if (\App\Support\Access\Sso\Provider::on())
        <div class="lg-or"><span>أو</span></div>
        <form method="POST" action="{{ route('login.sso') }}">@csrf<button class="btn full" type="submit">الدخول عبر {{ \App\Support\Access\Sso\Provider::name() }}</button></form>
    @endif
    @if ((string) setting('auth.passkeys_on', '1') === '1')
        <div class="lg-or"><span>أو</span></div>
        <button class="btn full" type="button" id="pk-login">🔑 الدخول بمفتاح المرور</button>
        <div class="flash bad" id="pk-err" style="display:none;margin-top:8px"></div>
    @endif
</div>
@if ((string) setting('auth.passkeys_on', '1') === '1')
@include('partials.passkey_js')
<script @cspNonce>
(function () {
    var btn = document.getElementById('pk-login'); if (!btn) return;
    if (!window.LynPasskey || !LynPasskey.supported) { btn.style.display = 'none'; return; }
    var err = document.getElementById('pk-err');
    btn.addEventListener('click', async function () {
        err.style.display = 'none'; btn.disabled = true; btn.textContent = '… بانتظار جهازك';
        try {
            var res = await LynPasskey.assert('{{ route('passkey.login.options') }}', '{{ route('passkey.login.verify') }}');
            if (res.ok && res.data.ok) { location.href = res.data.redirect || '/'; return; }
            err.textContent = res.data.error || 'تعذّر الدخول بمفتاح المرور'; err.style.display = 'block';
        } catch (e) { err.textContent = 'أُلغيت العملية أو تعذّرت'; err.style.display = 'block'; }
        btn.disabled = false; btn.textContent = '🔑 الدخول بمفتاح المرور';
    });
})();
</script>
@endif
</body>
</html>
