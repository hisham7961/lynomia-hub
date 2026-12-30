<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>تم تسجيل الرفض</title>
@include('partials.standalone_head')</head>
<body class="pagecenter">
<main class="wq-post cut">
    <span class="wq-env" aria-hidden="true"></span>
    @if ($other ?? false)
        <h1>أُغلقت هذه الوثيقة</h1>
        <p>رفض أحد الأطراف توقيع «{{ $req->title }}» فتوقفت دورتها.<br>ستتواصل معك الجهة المُرسلة إن صدرت نسخة جديدة.</p>
    @else
        <h1>تم تسجيل رفضك</h1>
        <p>سُجّل رفض توقيع «{{ $req->title }}» وأُبلغت الجهة المُرسلة بالسبب.<br>يمكنك إغلاق الصفحة.</p>
    @endif
</main>
</body>
</html>
