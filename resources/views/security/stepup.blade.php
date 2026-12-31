@extends('layouts.app')
@section('title', 'تأكيد الهوية')
@section('content')
<div class="se-lock">
    <header>
        <i class="se-shk" aria-hidden="true"></i>
        <h2>أكّد هويتك للمتابعة</h2>
        <div class="sub">هذا الفعلُ حسّاسٌ — أعد التحقّق مرةً، ثم يعمل التأكيدُ {{ $minutes }} دقائق</div>
    </header>
    <form method="POST" action="{{ route('stepup.verify') }}">
        @csrf
        <input type="hidden" name="next" value="{{ $next }}">
        <input type="hidden" name="typed" value="{{ $typed }}">
        <div class="se-ans">
            <label for="answer">{{ $method === 'totp' ? 'رمز التطبيق (٦ أرقام)' : 'كلمة المرور الحالية' }}</label>
            @if ($method === 'totp')
                <input class="inp mono ltr" id="answer" name="answer" inputmode="numeric" autocomplete="one-time-code"
                       maxlength="6" placeholder="123456" autofocus>
                <span class="sub fhint">من تطبيق المصادقة على هاتفك</span>
            @else
                <input class="inp" id="answer" name="answer" type="password" autocomplete="current-password" autofocus>
                <span class="sub fhint">كلمة مرور دخولك نفسها</span>
            @endif
        </div>
        <button class="btn p">تأكيد ومتابعة</button>
        <a class="btn ghost" href="{{ $typed === '' ? $next : route('stepup.show', ['next' => $next, 'typed' => $typed, 'cancel' => 1]) }}">إلغاء</a>
    </form>
    @if (! empty($hasPasskeys))
        <p class="se-or">أو</p>
        <button class="btn full" type="button" id="pk-stepup">🔑 أكّد بمفتاح المرور</button>
        <div class="flash bad" id="pk-err" style="display:none;margin-top:8px"></div>
    @endif
</div>
@if (! empty($hasPasskeys))
@include('partials.passkey_js')
<script @cspNonce>
(function () {
    var btn = document.getElementById('pk-stepup'); if (!btn) return;
    if (!window.LynPasskey || !LynPasskey.supported) { btn.style.display = 'none'; return; }
    var err = document.getElementById('pk-err');
    btn.addEventListener('click', async function () {
        err.style.display = 'none'; btn.disabled = true; btn.textContent = '… بانتظار جهازك';
        try {
            var res = await LynPasskey.assert('{{ route('passkey.stepup.options') }}', '{{ route('passkey.stepup.verify') }}');
            if (res.ok && res.data.ok) { location.href = @json(route('stepup.show', ['next' => $next, 'typed' => $typed])); return; }
            err.textContent = res.data.error || 'تعذّر التأكيد'; err.style.display = 'block';
        } catch (e) { err.textContent = 'أُلغيت العملية أو تعذّرت'; err.style.display = 'block'; }
        btn.disabled = false; btn.textContent = '🔑 أكّد بمفتاح المرور';
    });
})();
</script>
@endif
@endsection
