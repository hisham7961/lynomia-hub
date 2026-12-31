{{-- لوحُ السياق لمحادثةٍ مباشرة — الحضورُ الخشن (للتواصل لا للمراقبة) وروابطُ الطرف --}}
@php
    $presenceLabel = ['online' => 'متصل الآن', 'recent' => 'نشطٌ حديثاً', 'away' => 'بعيد', 'offline' => 'غير متصل'];
    $st = $dmPresence['state'] ?? 'offline';
@endphp

<div class="cx-ctxsec cx-face">
    <span class="cv-ava lg {{ 'h-' . \App\Support\Platform\Modules\Face::HUES[crc32((string) $other->id) % 8] }}"><span>{{ mb_substr($other->name, 0, 1) }}</span></span>
    <div><b>{{ $other->name }}</b></div>
    @if ($other->job_title && ! \App\Support\Platform\Modules\FieldMask::hidden('users', 'title'))<div class="sub">{{ $other->job_title }}</div>@endif
    <div class="sub">{{ $presenceLabel[$st] ?? 'غير متصل' }}</div>
</div>

<div class="cx-ctxsec">
    <div class="cx-ctxh">🔗 روابط</div>
    <a class="btn ghost sm" href="{{ route('dm.thread', $other->id) }}">✉️ الصندوقُ الكامل ⤢</a>
    {{-- §14 بدءُ مجموعةٍ من محادثة — مجموعةٌ **جديدة** تضمّ الطرفَ سلفاً، لا تُغيَّر المحادثةُ
         الخاصّةُ ولا تُنقَل رسائلُها. يُفتَح لوحُ الإنشاءِ والطرفُ محدَّدٌ مسبقاً. --}}
    <a class="btn ghost sm" href="{{ route('collab.center', ['new' => 'group', 'with' => $other->id]) }}">➕ إضافةُ أشخاص / بدءُ مجموعة</a>
    <div class="sub">تُنشئ مجموعةً جديدة — لا تُنقَل رسائلُ محادثتِكما الخاصّة.</div>
</div>

<div class="cx-ctxsec">
    <div class="sub">
        الحضورُ حالةٌ خشنةٌ من نبضةِ الجلسة — للتواصلِ لا للمراقبة. لا يُقرأ منها دوامٌ أو موقعٌ أو أداء.
    </div>
</div>
