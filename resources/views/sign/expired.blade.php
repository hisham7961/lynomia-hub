<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>انتهت صلاحية الرابط</title>
@include('partials.standalone_head')</head>
<body class="pagecenter">
<main class="wq-post cut">
    <span class="wq-env" aria-hidden="true"></span>
    @if ($cancelled ?? false)
        <h1>سُحب هذا الطلب</h1>
        <p>ألغت الجهة المُرسلة طلب توقيع «{{ $req->title }}» وأبطلت روابطه.<br>تواصل معها إن كنت تنتظر نسخة جديدة.</p>
    @elseif ($approval ?? false)
        <h1>الوثيقة قيد المراجعة الداخلية</h1>
        <p>«{{ $req->title }}» تمر بمراحل الاعتماد لدى الجهة المُرسلة.<br>ستصلك رسالة على بريدك فور جاهزيتها للتوقيع.</p>
    @else
        <h1>انتهت صلاحية هذا الرابط</h1>
        <p>انقضت المدة المحددة لتوقيع «{{ $req->title }}».<br>تواصل مع الجهة المُرسلة لإصدار رابطٍ جديد.</p>
    @endif
</main>
</body>
</html>
