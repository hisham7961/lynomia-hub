<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $req->title }} — بانتظار الدور</title>
@include('partials.standalone_head')
</head>
<body class="pagecenter">
<main class="wq-post wait">
    <span class="wq-env" aria-hidden="true"></span>
    <h1>{{ $req->title }}</h1>
    <div>مرحباً {{ $signer->name }} — التوقيع على هذه الوثيقة <b>متسلسل</b>،
        ودورك يأتي بعد توقيع «{{ $before->name }}».</div>
    <div>سنراسلك على بريدك فور حلول دورك — أو عد لهذا الرابط لاحقاً.</div>
</main>
</body>
</html>
