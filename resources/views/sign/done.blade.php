<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>تم التوقيع</title>
@include('partials.standalone_head')
</head>
<body class="pagecenter">
<main class="wq-post sealed">
    <span class="wq-env" aria-hidden="true"></span>
    <h1>تم التوقيع بنجاح</h1>
    <p>وُقّعت «{{ $req->title }}» بواسطة <b>{{ $req->signer_name }}</b><br>في {{ $req->signed_at?->format('Y-m-d H:i') }} — وأُبلغ الطرف الأول تلقائياً.</p>
    <div class="wq-code"><small>رمز التحقق من الوثيقة</small><b class="mono ltr">{{ $req->verify_code }}</b><small>تتحقق به من أصالة نسختك في أي وقت عبر {{ route('sign.verify') }}</small></div>
    <a class="btn p" href="{{ route('sign.doc', $token ?? $req->token) }}">نسختك النهائية (حفظ PDF)</a>
</main>
</body>
</html>
