{{-- اللوحُ الأوسط لمحادثةٍ مباشرة — نفسُ رسمِ الصندوق عبر dm._messages (لا نسختان).
     يتوقّع من الحاكم: $other $msgs $dmReactions $dmPresence $sinceCursor --}}
@php
    $presenceLabel = ['online' => 'متصل الآن', 'recent' => 'نشطٌ حديثاً', 'away' => 'بعيد', 'offline' => 'غير متصل'];
    $st = $dmPresence['state'] ?? 'offline';
    $suspended = ($other->status ?? '') !== 'نشط';
@endphp

<div class="cv-thread">
    <div class="cv-head">
        <span class="cv-ava {{ 'h-' . \App\Support\Platform\Modules\Face::HUES[crc32((string) $other->id) % 8] }}"><span>{{ mb_substr($other->name, 0, 1) }}</span></span>
        <div class="cv-who">
            <b>{{ $other->name }}</b>
            <small>{{ $presenceLabel[$st] ?? ((\App\Support\Platform\Modules\FieldMask::hidden('users', 'title') ? null : $other->job_title) ?: 'لم يدخل بعد') }}</small>
        </div>
        @if ($suspended)<span class="bdg bad" title="لن تصل رسالتُك إلى صندوقٍ يفتحه أحد">⏸ موقوف</span>@endif
        <a class="btn ghost xs" href="{{ route('dm.thread', $other->id) }}" title="الصندوقُ الكامل">⤢ كاملة</a>
    </div>

    @if ($suspended)
        <div class="cv-note">⏸ <b>هذا الحساب موقوف</b> — تقرأ ما مضى ولا تُرسل جديداً.</div>
    @endif

    {{-- §39 الاستطلاعُ التدريجيّ + §typing الكتابة --}}
    <div hidden data-collab-poll data-kind="dm" data-target="cx-dmbox"
         data-poll-url="{{ route('dm.since', $other->id) }}" data-cursor="{{ $sinceCursor ?? '' }}"
         data-typing-url="{{ route('dm.typing', $other->id) }}" data-composer="#cx-dm-body"
         data-typing-box="cx-dm-typing" data-csrf="{{ csrf_token() }}"></div>

    <div class="cv-log" id="cx-dmbox" tabindex="0" role="log" aria-label="الرسائل">
        @include('dm._messages', ['msgs' => $msgs, 'other' => $other, 'dmReactions' => $dmReactions ?? []])
    </div>

    <div class="cv-typing" id="cx-dm-typing" hidden aria-live="polite"></div>

    <form method="POST" action="{{ route('dm.send', $other->id) }}" enctype="multipart/form-data"
          class="cv-write" id="cx-dmform"
          @if ($suspended) hidden @endif>
        @csrf
        <label class="vh" for="cx-dm-body">نص الرسالة</label>
        <textarea class="inp" id="cx-dm-body" name="body" rows="1" required maxlength="4000"
                  placeholder="اكتب رسالة…" title="Enter للإرسال، وShift+Enter لسطرٍ جديد"></textarea>
        <label class="cv-clip" title="أرفق ملفاً">📎<span class="vh">أرفق ملفاً</span><input type="file" name="att" class="vh"></label>
        <button class="btn p sm" type="submit">إرسال</button>
    </form>
    @error('body')<div class="err">{{ $message }}</div>@enderror
</div>

<script @cspNonce>
(function () {
    var box = document.getElementById('cx-dmbox');
    if (box) box.scrollTop = box.scrollHeight;
    var ta = document.getElementById('cx-dm-body'), form = document.getElementById('cx-dmform');
    if (ta && form) {
        ta.addEventListener('input', function () { ta.style.height = 'auto'; ta.style.height = Math.min(120, ta.scrollHeight) + 'px'; });
        ta.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && ! e.shiftKey) { e.preventDefault(); if (ta.value.trim()) form.submit(); }
        });
        ta.focus();
    }
})();
</script>
<script src="{{ asset('js/collab-poll.js') }}?v={{ config('hub.version') }}" defer></script>
