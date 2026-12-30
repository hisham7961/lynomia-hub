<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>وضع كلمة السرّ — {{ setting('app.name', config('app.name')) }}</title>
@include('partials.standalone_head')
@if ($brand = hub_brand_css())<style>{!! $brand !!}</style>@endif
</head>
<body class="loginbg">
@include('lds.thread')
<div class="logincard">
    @if ($logo = setting('app.logo'))<img src="{{ asset('storage/' . $logo) }}" alt="" class="lg-logo">
    @else<div class="loginmark">🔐</div>@endif
    <ol class="lg-steps" aria-label="الخطوات"><li class="done">التحقّق</li><li class="on" aria-current="step">كلمة السرّ</li><li class="">الدخول</li></ol>
    <h1>ضع كلمةَ سرّك</h1>
    <p class="sub">اختر كلمةَ سرٍّ قويّةً لحسابك — أنت وحدَك من يعرفها</p>

    @if ($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif

    <form method="POST" action="{{ route('activate.set', $token) }}">
        @csrf
        <label for="lg-0">كلمة السرّ الجديدة</label>
        <input id="lg-0" class="inp" type="password" name="password" autocomplete="new-password" required autofocus>
        <label for="lg-1">تأكيد كلمة السرّ</label>
        <input id="lg-1" class="inp" type="password" name="password_confirmation" autocomplete="new-password" required>
        <p class="sub">لا تقلّ عن {{ (int) setting('auth.pw_min', 10) }} خانات، وتحوي أحرفاً وأرقاماً وحالةً مختلطة.</p>
        <button class="btn p full" type="submit">تفعيل الحساب والدخول</button>
    </form>
</div>
</body>
</html>
