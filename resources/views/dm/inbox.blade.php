@extends('layouts.app')
@section('title', $other ? 'محادثة — ' . $other->name : 'الرسائل')
@section('content')
@php
    $me = auth()->id();
    $hueOf = fn ($id) => 'h-' . \App\Support\Platform\Modules\Face::HUES[crc32((string) $id) % 8];
    $fmtSeen = function ($p) {
        if (! $p) return null;
        return $p['online'] ? 'متصل الآن' : 'آخر ظهور ' . $p['at']->diffForHumans();
    };
@endphp

<div class="tk-top">
    <h2>الرسائل</h2><p>بينك وبين زميلك وحدكما</p>
    <form method="GET" action="{{ route('dm.inbox') }}" class="cv-start">
        <label class="vh" for="dm-to">ابدأ محادثة مع</label>
        <select class="inp" id="dm-to" name="to" data-submit-on-change="filled">
            <option value="">✉️ محادثة جديدة مع…</option>
            @foreach ($all as $uid => $name)<option value="{{ $uid }}">{{ $name }}</option>@endforeach
        </select>
        <button class="btn sm" type="submit">فتح المحادثة</button>
    </form>
</div>

{{-- لوحان: المحادثات إلى جانب الخيط — لا صفحتان تُفتحان بالتناوب.
     **الترتيب في المصدر يضع الكتابة أولاً** حين لا محادثة مفتوحة: على الجوال
     ينهار العمودان إلى عمود، وكان لوحُ المحادثات الفارغ يملأ الشاشة فيبقى
     صندوق الكتابة تحت الطيّة — فمن دخل ولم يُمرِّر لا يجد أين يكتب.
     وعلى الشاشة الواسعة يُعيد `order` العمودين إلى مكانيهما بلا تغيير. --}}
<div class="dmwrap {{ $other ? 'thread' : 'fresh' }}">
    {{-- بلا محادثةٍ مفتوحة: الكتابةُ أولاً في المصدر — فمن لا شيء عنده ليقرأه
         يجب أن يرى أين يكتب قبل أن يرى قائمةَ اللاشيء --}}
    @unless ($other)
        <div class="dmthread">@include('dm._compose')</div>
    @endunless

    <div class="dmlist cv-side">
        {{-- البحثُ يصل الخادم فيقرأ **نصّ الرسائل**، والترشيح الفوري يبقى
             للقائمة الظاهرة — سرعةٌ بلا فقدِ ما لا يظهر --}}
        <form method="GET" action="{{ route('dm.inbox') }}" data-noguard class="cv-find">
            <input class="inp" id="dmq" name="q" value="{{ $q ?? '' }}"
                   placeholder="🔎 ابحث في نصّ الرسائل" autocomplete="off" aria-label="ابحث في نصّ الرسائل">
            <button class="btn sm" type="submit">بحث</button>
            @if (($q ?? '') !== '')
                <a class="btn ghost sm" href="{{ route('dm.inbox') }}" title="امسح البحث">✕</a>
            @endif
        </form>
        {{-- الارتفاع المحجوز لِما فيه محادثاتٌ تُمرَّر؛ ولوحٌ فارغ لا يحجز شاشةً --}}
        <div class="cv-rows">
            @forelse ($threads as $t)
                @php $p = $presence[$t['other']] ?? null; @endphp
                <a class="dmrow" data-q="{{ mb_strtolower(($users[$t['other']] ?? '') . ' ' . $t['last']->body) }}"
                   href="{{ route('dm.thread', $t['other']) }}" @if ($open === $t['other']) aria-current="page" @endif>
                    <span class="cv-ava {{ $hueOf($t['other']) }}">
                        <span>{{ mb_substr($users[$t['other']] ?? '؟', 0, 1) }}</span>
                        @if ($p && $p['online'])
                            <i title="متصل الآن"><span class="vh">متصل الآن</span></i>
                        @endif
                    </span>
                    <div class="cv-who">
                        <b>{{ $users[$t['other']] ?? 'مستخدم محذوف' }}</b>
                        <small>
                            {{ $t['last']->from_id === $me ? 'أنت: ' : '' }}{{ \Illuminate\Support\Str::limit($t['last']->body, 46) }}
                        </small>
                    </div>
                    <div class="cv-end">
                        <time>{{ $t['last']->created_at?->diffForHumans(null, true) }}</time>
                        @if ($t['unread'])<span class="nbdg">{{ $t['unread'] }}</span>@endif
                    </div>
                </a>
            @empty
                <div class="empty"><span class="big">💬</span>
                    لا محادثات بعد — اختر زميلاً من «محادثة جديدة»</div>
            @endforelse
            <div class="tk-hint cv-none" id="dmnone" hidden>لا محادثة تطابق بحثك.</div>
        </div>
    </div>

    @if (($q ?? '') !== '')
        <div class="dmthread">
            <div class="cv-hits">
                <h3>نتائج البحث عن «{{ $q }}» ({{ $hitsN }}){{ $hitsN > 60 ? ' — معروضٌ منها الأحدثُ' : '' }}</h3>
                @forelse ($hits as $h)
                    <a class="hitrow" href="{{ route('dm.thread', $h['other']) }}">
                        <div>
                            <b>{{ $users[$h['other']] ?? 'مستخدم محذوف' }}</b>
                            <time>{{ $h['msg']->created_at?->format('Y-m-d H:i') }}</time>
                            @if ($h['msg']->from_id === $me)<span class="bdg">أنت</span>@endif
                        </div>
                        <p>{{ \Illuminate\Support\Str::limit($h['msg']->body, 160) }}</p>
                    </a>
                @empty
                    <div class="empty"><span class="big">🔎</span>
                        لا رسالة تطابق «{{ $q }}» في محادثاتك.</div>
                @endforelse
            </div>
        </div>
    @elseif ($other)
    <div class="dmthread cv-thread">
        @php $p = $presence[$other->id] ?? null; @endphp
            <header class="cv-head">
                <span class="cv-ava {{ $hueOf($other->id) }}"><span>{{ mb_substr($other->name, 0, 1) }}</span>@if ($p && $p['online'])<i></i>@endif</span>
                <div class="cv-who">
                    <b>{{ $other->name }}</b>
                    <small>{{ $fmtSeen($p) ?? ((\App\Support\Platform\Modules\FieldMask::hidden('users', 'title') ? null : $other->job_title) ?: 'لم يدخل بعد') }}</small>
                </div>
                @if (($other->status ?? '') !== 'نشط')
                    <span class="bdg bad" title="لن تصل رسالتُك إلى صندوقٍ يفتحه أحد">⏸ موقوف</span>
                @endif
                <a class="btn ghost xs" href="{{ route('dm.inbox') }}">كل المحادثات</a>
            </header>
            @if (($other->status ?? '') !== 'نشط')
                <div class="cv-note">
                    <div>⏸ <b>هذا الحساب موقوف</b> — تقرأ ما مضى ولا تُرسل جديداً؛
                    رسالةٌ إلى صندوقٍ لا يفتحه أحد ليست رسالة.</div>
                </div>
            @endif

            {{-- §39 الاستطلاعُ التدريجيّ — رسائلُ جديدةٌ منذ مؤشّرٍ بلا إعادةِ جلبِ الخيط.
                 ومؤشّرُ الكتابةِ العابر (Typing): يُلمِّح عند إدخالِ الحقل ويُعرَض في النبضة. --}}
            <div hidden data-collab-poll data-kind="dm" data-target="dmbox"
                 data-poll-url="{{ route('dm.since', $other->id) }}" data-cursor="{{ $sinceCursor ?? '' }}"
                 data-typing-url="{{ route('dm.typing', $other->id) }}" data-composer="#dm-body"
                 data-typing-box="dm-typing" data-csrf="{{ csrf_token() }}"></div>
            <div class="cv-log" id="dmbox" tabindex="0" role="log" aria-label="الرسائل">
                @include('dm._messages', ['msgs' => $msgs, 'other' => $other, 'dmReactions' => $dmReactions ?? []])
            </div>

            {{-- مؤشّرُ الكتابةِ العابر — يُملأ حيّاً من النبضة، ويختفي عند غيابِ الإشارة --}}
            <div class="cv-typing" id="dm-typing" hidden aria-live="polite"></div>

            <form method="POST" action="{{ route('dm.send', $other->id) }}" enctype="multipart/form-data"
                  class="cv-write" id="dmform"
                  @if (($other->status ?? '') !== 'نشط') hidden @endif>
                @csrf
                <label class="vh" for="dm-body">نص الرسالة</label>
                <textarea class="inp" id="dm-body" name="body" rows="1" required maxlength="4000"
                          placeholder="اكتب رسالة…" title="Enter للإرسال، وShift+Enter لسطرٍ جديد"></textarea>
                <label class="cv-clip" title="أرفق ملفاً">📎<span class="vh">أرفق ملفاً</span><input type="file" name="att" class="vh"></label>
                <button class="btn p sm" type="submit">إرسال</button>
            </form>
            @error('body')<div class="err">{{ $message }}</div>@enderror
    </div>
    @endif
</div>

<script @cspNonce>
(function () {
    var box = document.getElementById('dmbox');
    if (box) box.scrollTop = box.scrollHeight;

    var ta = document.getElementById('dm-body'), form = document.getElementById('dmform');
    if (ta && form) {
        ta.addEventListener('input', function () {
            ta.style.height = 'auto'; ta.style.height = Math.min(120, ta.scrollHeight) + 'px';
        });
        ta.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && ! e.shiftKey) { e.preventDefault(); if (ta.value.trim()) form.submit(); }
        });
        ta.focus();
    }

    var q = document.getElementById('dmq'), none = document.getElementById('dmnone');
    if (q) q.addEventListener('input', function () {
        var t = (q.value || '').trim().toLowerCase(), n = 0;
        document.querySelectorAll('.dmrow').forEach(function (r) {
            var ok = ! t || r.dataset.q.indexOf(t) > -1;
            r.style.display = ok ? '' : 'none';
            if (ok) n++;
        });
        none.hidden = !!n;
    });
})();
</script>
@if ($open)
    <script src="{{ asset('js/collab-poll.js') }}?v={{ config('hub.version') }}" defer></script>
@endif
@endsection
