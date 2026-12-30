<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $link->title }} — {{ setting('app.name', config('app.name')) }}</title>
<script src="{{ asset('js/actions.js') }}?v={{ config('hub.version') }}" defer></script>
<link href="{{ asset('css/fonts.css') }}?v={{ config('hub.version') }}" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ config('hub.version') }}">
<link rel="stylesheet" href="{{ asset('css/lds.css') }}?v={{ config('hub.version') }}">
<link rel="stylesheet" href="{{ asset('css/ux-kit.css') }}?v={{ config('hub.version') }}">
<link rel="stylesheet" href="{{ asset('css/ux.css') }}?v={{ config('hub.version') }}">
<link rel="stylesheet" href="{{ asset('css/ux-faces.css') }}?v={{ config('hub.version') }}">
<link rel="stylesheet" href="{{ asset('css/ux-pages.css') }}?v={{ config('hub.version') }}">
</head>
<body class="loginbg" @if ($link->no_download) data-no-contextmenu @endif>
<main class="wq-share">
    <header><h1>{{ $link->title }}</h1>
        @if ($link->no_download)<span class="bdg wn">عرض فقط، التنزيل ممنوع</span>
        @else<a class="btn p" href="{{ route('share.file', [$link->token, 'dl' => 1]) }}">تنزيل</a>@endif</header>
    <div class="wq-pane">
        @if ($link->no_download)<div class="wq-wm" aria-hidden="true">@for ($i = 0; $i < 24; $i++)<span>{{ setting('app.name', 'Lynomia') }} · {{ $stamp }}</span>@endfor</div>@endif
        @if (str_starts_with((string) $link->mime, 'image/'))
            <img src="{{ route('share.file', $link->token) }}" alt="{{ $link->title }}">
        @elseif ($link->mime === 'application/pdf')
            <iframe title="{{ $link->title }}" src="{{ route('share.file', $link->token) }}#toolbar={{ $link->no_download ? 0 : 1 }}"></iframe>
        @elseif (! $link->no_download)<p>هذا النوع من الملفات لا يُعاين في المتصفح — نزّله بالزر أعلاه</p>
        @else<p>هذا الملف بوضع «عرض فقط» ونوعه لا يُعاين في المتصفح — اطلب من المرسل السماح بالتنزيل</p>@endif
    </div>
    <footer>مُشارك عبر {{ setting('app.name', 'Lynomia Hub') }} — المشاهدات مسجلة</footer>
</main>
</body>
</html>
