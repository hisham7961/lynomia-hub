<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>لا اتصال — {{ setting('app.name', config('app.name')) }}</title>
<style>
/* مكتفيةٌ بذاتها: لا ورقةَ أنماطٍ مضمونةٌ بلا شبكة */
body{font-family:Alexandria,Tajawal,system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;background:#101113;color:#f2f3f4;overflow-x:hidden}
.box{padding:32px 24px;max-width:560px;width:100%;box-sizing:border-box}
.wire{display:flex;align-items:center;gap:18px;margin-bottom:38px}
.wire i{flex:1;height:12px;border-radius:6px;background:#45e0c8}.wire i:last-child{background:repeating-linear-gradient(90deg,#4a4d53 0 12px,transparent 12px 22px)}
.wire b{width:22px;height:22px;border-radius:50%;background:#d5f53c;flex:none}
h1{font-size:34px;line-height:1.45;margin:0 0 12px}
ul{color:#b9bdc4;line-height:2.1;margin:0 0 28px;padding-inline-start:20px;font-size:15.5px}
a{display:inline-flex;align-items:center;min-height:52px;background:#f2f3f4;color:#101113;text-decoration:none;padding:0 28px;border-radius:26px;font-weight:600}
a:focus-visible{outline:3px solid #d5f53c;outline-offset:3px}
</style>
</head>
<body>
<main class="box">
    <div class="wire" aria-hidden="true"><i></i><b></b><i></i></div>
    <h1>لا اتصال بالإنترنت</h1>
    <ul>
        <li>الصفحات التي زرتها مؤخراً قد تفتح من النسخة المحفوظة على جهازك.</li>
        <li>مسودات النماذج غير المحفوظة تبقى محفوظة محلياً حتى يعود الاتصال.</li>
    </ul>
    <a href="/">إعادة المحاولة</a>
</main>
</body>
</html>
