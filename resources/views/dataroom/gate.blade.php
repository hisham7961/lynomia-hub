<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>مستند محمي — {{ setting('app.name', config('app.name')) }}</title>
@include('partials.standalone_head')
</head>
<body class="loginbg">
<main class="wq-post">
    <span class="wq-env" aria-hidden="true"></span>
    <h1>{{ $title }}</h1>
    <p>هذا المستند محمي بكلمة مرور زوّدك بها المرسل</p>
    @if ($errors->any())<p class="wq-say bad" role="alert">{{ $errors->first() }}</p>@endif
    <form method="POST" action="{{ route('share.unlock', $token) }}">
        @csrf
        <label for="gp">كلمة المرور</label>
        <input class="inp ltr" id="gp" type="password" name="password" required autofocus>
        <button class="btn p" type="submit">فتح المستند</button>
    </form>
</main>
</body>
</html>
