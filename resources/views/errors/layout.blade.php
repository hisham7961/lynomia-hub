<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('code') — {{ rescue(fn () => setting('app.name', config('app.name')), config('app.name'), false) }}</title>
@include('partials.standalone_head')
</head>
<body class="loginbg er-bg">
{{-- الخطُّ ينقطع عند رقمِ الخطأ: القطعُ هو الرسالة --}}
<div class="er-line" role="presentation"><i></i><i></i></div>
<main class="er">
    <div class="er-code"><b class="ltr">@yield('code')</b><span role="presentation">@yield('icon')</span></div>
    <h1>@yield('title')</h1>
    <p>@hasSection('msg')@yield('msg')@else{{ $exception?->getMessage() ?: '' }}@endif</p>
    <div class="er-do">
        <a class="btn p" href="{{ url('/') }}">→ لوحة التحكم</a>
        {{-- رجوعٌ بمستمِعٍ (`data-go-back`) لا برابط `javascript:` تحجبه السياسةُ الصارمة؛ والوجهةُ الاحتياطيّةُ الصفحةُ السابقة --}}
        <a class="btn ghost" href="{{ rescue(fn () => url()->previous(), url('/'), false) }}" data-go-back>رجوع</a>
    </div>
    @php $rid = rescue(fn () => \App\Support\Platform\Api::requestId(), null, false); @endphp
    @if ($rid)
        {{-- معرّفُ الطلب: يربط هذه الشاشة بصفّ مركز الأخطاء والتدقيق نفسِه --}}
        <small class="mono ltr" title="أرفقه عند طلب الدعم">request_id: {{ $rid }}</small>
    @endif
</main>
</body>
</html>
