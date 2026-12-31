{{-- السؤالُ بالصوت (C-027). الأصل: premier-dash bcbd06372 backend/resources/js/composables/useDictation.js
     الكلماتُ تُضاف إلى المربّع ولا يُرسَل السؤالُ من نفسه. ومتصفّحٌ لا يسجّل لا يرى الزرّ. --}}
<script @cspNonce>
(function () {
    var go = document.querySelector('[data-ask-voice]'), drop = document.querySelector('[data-ask-voice-drop]'),
        said = document.querySelector('[data-ask-voice-said]'), box = document.getElementById('ask-q');
    var kind = window.MediaRecorder && navigator.mediaDevices && navigator.mediaDevices.getUserMedia
        && [['audio/webm;codecs=opus', 'webm'], ['audio/mp4', 'm4a'], ['audio/ogg;codecs=opus', 'ogg']].filter(function (k) { return MediaRecorder.isTypeSupported(k[0]); })[0];
    if (!go || !box || !kind) return;
    var idle = go.textContent, most = +go.dataset.most, rec = null, parts = [], from = 0, tick = null, keep = false, asking = false;
    go.hidden = false;
    var clock = function (s) { return Math.floor(s / 60) + ':' + ('0' + Math.floor(s % 60)).slice(-2); };
    var rest = function (text) { go.textContent = idle; go.disabled = false; drop.hidden = true; said.textContent = text || ''; };
    var release = function (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); };
    var stop = function (send) { if (!rec) return; keep = send; clearInterval(tick); if (rec.state !== 'inactive') rec.stop(); };
    var send = function (blob, seconds) {
        go.disabled = true; drop.hidden = true; go.textContent = idle; said.textContent = 'يحوّل كلامك إلى نص…';
        var f = new FormData();
        f.append('_token', document.querySelector('#askform [name=_token]').value);
        f.append('seconds', seconds.toFixed(1));
        f.append('recording', blob, 'question.' + kind[1]);
        fetch(go.dataset.askVoice, { method: 'POST', body: f, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return [r, d]; }); })
            .then(function (x) {
                var d = x[1];
                if (!x[0].ok || !d.ok) { rest(x[0].status === 429 ? 'سجّلت كثيراً في دقيقة. انتظر قليلاً ثم أعد.' : (d.message || 'لم يتحوّل التسجيل. أعد المحاولة أو اكتب سؤالك.')); return; }
                // ما كُتب يبقى، ويُضاف إليه ما قيل
                var all = (box.value.trim() ? box.value.trim() + ' ' : '') + d.text, cut = d.cut || all.length > box.maxLength;
                box.value = all.slice(0, box.maxLength);
                box.dispatchEvent(new Event('input', { bubbles: true }));
                rest(cut ? 'كلامك أطول من حدّ السؤال فقُصّ آخره. اقرأه ثم اضغط «اسأل».' : 'اقرأ ما كُتب وصحّحه، ثم اضغط «اسأل».');
                box.focus();
            })
            .catch(function () { rest('انقطع الاتصال قبل أن يتحوّل التسجيل. أعد المحاولة أو اكتب سؤالك.'); });
    };
    go.addEventListener('click', function () {
        if (rec) { stop(true); return; }
        if (asking) return;
        asking = true;
        navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
            asking = false; parts = []; keep = false;
            rec = new MediaRecorder(stream, { mimeType: kind[0], audioBitsPerSecond: 32000 });
            rec.ondataavailable = function (e) { if (e.data.size) parts.push(e.data); };
            rec.onstop = function () {
                var seconds = (Date.now() - from) / 1000, blob = new Blob(parts, { type: kind[0].split(';')[0] });
                clearInterval(tick); release(stream); rec = null; parts = [];
                keep ? send(blob, Math.min(seconds, most)) : rest('أُلغي التسجيل ولم يُرسل.');
            };
            rec.start(); from = Date.now();
            go.textContent = '⏹️ أنهِ وحوّله نصّاً'; drop.hidden = false; said.textContent = 'يسجّل 0:00';
            tick = setInterval(function () {
                var s = (Date.now() - from) / 1000;
                said.textContent = 'يسجّل ' + clock(s) + ' من ' + clock(most);
                // ثانيتان دون الحدّ، فلا يُردّ ما وقف عنده
                if (s >= most - 2) stop(true);
            }, 250);
        }).catch(function (e) {
            asking = false;
            rest(e && (e.name === 'NotAllowedError' || e.name === 'SecurityError') ? 'الميكروفون غير مسموح لهذا الموقع. اسمح به من إعدادات المتصفح أو اكتب سؤالك.' : 'لم يُعثر على ميكروفون. اكتب سؤالك.');
        });
    });
    drop.addEventListener('click', function () { stop(false); });
    window.addEventListener('pagehide', function () { stop(false); });
})();
</script>
