<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }} — توقيع</title>
@include('partials.standalone_head')
</head>
<body class="pagecenter">
<main class="wq-post ">
    <span class="wq-env" aria-hidden="true"></span>
    <h1>{{ $title }}</h1>
    @if (($signer ?? null))
        {{-- موقّع مستقل (v2.120): بوابته رمز تحقق بريدي يُستهلك مرة — لا كلمة سر مشتركة --}}
        <div class="wq-lead">مرحباً {{ $signer->name }}</div>
        <div class="wq-lead">وثيقة محمية — اطلب رمز التحقق على بريدك ثم أدخله</div>
        @if (session('err'))<div class="wq-say bad" role="alert">{{ session('err') }}</div>@endif
        @if (session('ok'))<div class="wq-say ok" role="status">{{ session('ok') }}</div>@endif
        <form method="POST" action="{{ route('sign.otp', $signer->token) }}">
            @csrf
            <button class="btn ghost full">أرسل رمز التحقق إلى {{ Str::mask($signer->email ?? '', '•', 2, max(1, mb_strlen((string) $signer->email) - 6)) }}</button>
        </form>
        <form method="POST" action="{{ route('sign.unlock', $signer->token) }}">
            @csrf
            <input class="inp ltr" type="text" inputmode="numeric" name="otp" maxlength="6" placeholder="——————"
                   autocomplete="one-time-code" aria-label="رمز التحقق" data-wq-code>
            <button class="btn p full">فتح الوثيقة</button>
        </form>
    @else
        <div class="wq-lead">وثيقة محمية — أدخل كلمة السر التي وصلتك</div>
        @if (session('err'))<div class="wq-say bad" role="alert">{{ session('err') }}</div>@endif
        <form method="POST" action="{{ route('sign.unlock', $token) }}">
            @csrf
            <input class="inp" type="password" name="pass" placeholder="كلمة السر" aria-label="كلمة السر" autofocus>
            <button class="btn p full">فتح الوثيقة</button>
        </form>
    @endif
</main>
</body>
</html>
