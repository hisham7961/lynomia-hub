<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $req->title }} — للتوقيع</title>
@include('partials.standalone_head')
</head>
<body class="pagedoc">
@php $opts = $opts ?? []; $proposalHtml = $proposalHtml ?? null; @endphp
<main class="wq-room">
    <div>
    {{-- البوّابة العامة: العرضُ الاحترافيّ للمشروع إن كان الطلبُ مربوطاً بعرض --}}
    @if ($proposalHtml)<div class="wq-prop">{!! $proposalHtml !!}</div>@endif
    <article class="wq-sheet big">
        <header><h1>{{ $req->title }}</h1><span>رمز التحقق <b class="mono ltr">{{ $req->verify_code }}</b></span></header>
        <div class="wq-body">{{ $req->body }}</div>
        @if ($req->status === 'وُقّع')<span class="apstamp ok">موقّع</span>@elseif ($req->status === 'رُفض')<span class="apstamp bad">مرفوض</span>@endif
    </article>
    </div>
    <aside class="wq-hand">
    @if ($req->status === 'وُقّع')
        <h2>هذه الوثيقة موقعة</h2>
        <p>بواسطة {{ $req->signer_name }} في {{ $req->signed_at?->format('Y-m-d H:i') }}</p>
        <a class="btn p" href="{{ route('sign.doc', $token ?? $req->token) }}">نسختك النهائية (طباعة / PDF)</a>
    @elseif ($req->status === 'رُفض')
        <h2>رُفض توقيع هذه الوثيقة</h2>
    @else
        <h2>التوقيع</h2>
        <p>اقرأ الوثيقة كاملةً، فتوقيعُك إقرارٌ بقراءتها والموافقة على بنودها.</p>
            <form method="POST" action="{{ route('sign.sign', $token ?? $req->token) }}" id="sform">
                @csrf
                <div class="fld"><label for="sn">الاسم الكامل <b class="req">*</b></label>
                    <input class="inp" id="sn" autocomplete="name" name="signer_name" required maxlength="160" placeholder="اكتب اسمك كما في الهوية"></div>
                @if ($opts['idno'] ?? false)
                    <div class="fld"><label for="sid">رقم الهوية / السجل <b class="req">*</b></label>
                        <input class="inp ltr" id="sid" name="signer_id_no" required maxlength="60" placeholder="123456789012"></div>
                @endif

                @if ($opts['selfie'] ?? false)
                    <div class="fld">
                        <label>صورة تحقق (سيلفي) <b class="req">*</b> <span class="sub">— تُلتقط بموافقتك وتُرفق بالتوقيع</span></label>
                        <video id="cam" autoplay playsinline muted
                               class="wq-cam" style="display:none"></video>
                        <img id="shot" alt="" class="wq-cam" style="display:none">
                        <div class="wq-do">
                            <button class="btn ghost sm" type="button" id="camBtn">تشغيل الكاميرا</button>
                            <button class="btn sm" type="button" id="snapBtn" style="display:none">التقاط</button>
                            <button class="btn ghost sm" type="button" id="retryBtn" style="display:none">إعادة</button>
                        </div>
                        <input type="hidden" name="selfie" id="selfieData">
                    </div>
                @endif

                <span class="wq-lab" id="padl">ارسم توقيعك على السطر <b class="req">*</b></span>
                <div class="wq-pad"><canvas id="pad" width="700" height="220" role="img" aria-labelledby="padl"></canvas></div>
                <input type="hidden" name="signature" id="sig">
                <div class="wq-do">
                    <button class="btn p" type="submit" id="signbtn" disabled>أوقّع وأوافق</button>
                    <button class="btn ghost" type="button" id="clearbtn">مسح التوقيع</button>
                </div>
            </form>

        <p class="wq-nil">يُسجَّل مع التوقيع: عنوان الشبكة والجهاز والوقت{{ ($opts['selfie'] ?? false) ? ' وصورة التحقق' : '' }}.</p>
        @if ($opts['decline'] ?? true)
            <details class="wq-no"><summary>لا أوافق — أريد رفض التوقيع</summary>
                <form method="POST" action="{{ route('sign.decline', $token ?? $req->token) }}">
                    @csrf
                    <label for="why">سبب الرفض <small>يصل للجهة المُرسلة</small></label>
                    <input class="inp" id="why" name="reason" required maxlength="400">
                    <button class="btn dn">تأكيد الرفض</button>
                </form>
            </details>
        @endif
    @endif
    </aside>
</main>
<script @cspNonce>
(function () {
    var c = document.getElementById('pad'); if (!c) return;
    var ctx = c.getContext('2d'), drawing = false, drew = false;
    ctx.lineWidth = 2.4; ctx.lineCap = 'round'; ctx.strokeStyle = '#17202E';
    function pos(e) {
        var r = c.getBoundingClientRect(), t = e.touches ? e.touches[0] : e;
        return { x: (t.clientX - r.left) * (c.width / r.width), y: (t.clientY - r.top) * (c.height / r.height) };
    }
    function chk() {
        var needSelfie = document.getElementById('selfieData');
        var okSelfie = ! needSelfie || needSelfie.value.length > 100;
        document.getElementById('signbtn').disabled = ! (drew && okSelfie);
    }
    window.__chk = chk;
    function start(e) { drawing = true; var p = pos(e); ctx.beginPath(); ctx.moveTo(p.x, p.y); e.preventDefault(); }
    function move(e) { if (!drawing) return; var p = pos(e); ctx.lineTo(p.x, p.y); ctx.stroke(); drew = true; chk(); e.preventDefault(); }
    function end() { drawing = false; }
    c.addEventListener('mousedown', start); c.addEventListener('mousemove', move); addEventListener('mouseup', end);
    c.addEventListener('touchstart', start, { passive: false }); c.addEventListener('touchmove', move, { passive: false }); c.addEventListener('touchend', end);
    document.getElementById('clearbtn').addEventListener('click', function () {
        ctx.clearRect(0, 0, c.width, c.height); drew = false; chk();
    });
    document.getElementById('sform').addEventListener('submit', function (e) {
        if (!drew) { e.preventDefault(); return; }
        document.getElementById('sig').value = c.toDataURL('image/png');
    });
})();
/* كاميرا التحقق — بموافقة صريحة من المتصفح، والصورة تُلتقط بزر المستخدم نفسه */
(function () {
    var camBtn = document.getElementById('camBtn'); if (!camBtn) return;
    var video = document.getElementById('cam'), shot = document.getElementById('shot');
    var snap = document.getElementById('snapBtn'), retry = document.getElementById('retryBtn');
    var stream = null;
    camBtn.addEventListener('click', function () {
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: 640 } }).then(function (s) {
            stream = s; video.srcObject = s;
            video.style.display = 'block'; shot.style.display = 'none';
            camBtn.style.display = 'none'; snap.style.display = ''; retry.style.display = 'none';
        }).catch(function () { alert('تعذّر فتح الكاميرا — اسمح بالوصول ثم أعد المحاولة'); });
    });
    snap.addEventListener('click', function () {
        var cv = document.createElement('canvas');
        cv.width = video.videoWidth || 640; cv.height = video.videoHeight || 480;
        cv.getContext('2d').drawImage(video, 0, 0);
        var data = cv.toDataURL('image/jpeg', 0.85);
        document.getElementById('selfieData').value = data;
        shot.src = data; shot.style.display = 'block'; video.style.display = 'none';
        snap.style.display = 'none'; retry.style.display = '';
        if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
        if (window.__chk) window.__chk();
    });
    retry.addEventListener('click', function () {
        document.getElementById('selfieData').value = '';
        shot.style.display = 'none'; retry.style.display = 'none'; camBtn.style.display = '';
        if (window.__chk) window.__chk();
    });
})();
</script>
</body>
</html>
