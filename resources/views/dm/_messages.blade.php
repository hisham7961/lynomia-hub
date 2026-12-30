{{-- خطُّ المحادثةِ المباشرة — يتوقّع $msgs · $other · اختيارياً $dmReactions.
     مشتركٌ بين الصندوق (dm/inbox) ومركزِ التواصلِ الموحّد (collaboration/center) — رسمٌ
     واحدٌ لا نسختان تتفارقان. صاحبُ الرسالةِ يمين والوارد يسار كالمعتاد. --}}
@php $me = auth()->id(); $lastDay = null; $lastFrom = null; @endphp
@forelse ($msgs as $m)
    @php
        $mine = $m->from_id === $me;
        $day = $m->created_at?->toDateString();
        $newDay = $day !== $lastDay;
        $grouped = ! $newDay && $lastFrom === $m->from_id;
        $lastDay = $day; $lastFrom = $m->from_id;
    @endphp
    @if ($newDay)
        <div class="cv-day">
            {{ $m->created_at?->isToday() ? 'اليوم' : ($m->created_at?->isYesterday() ? 'أمس' : $m->created_at?->format('Y-m-d')) }}
        </div>
    @endif
    {{-- الوارد يمين والصادر يسار كما في تطبيقات المحادثة العربية · مرساةُ الرابط الدائم --}}
    <div class="msgw {{ $mine ? 'mine' : 'theirs' }} {{ $grouped ? 'more' : '' }}" id="dm-{{ $m->id }}">
        @if ($m->deleted_at)
            {{-- أثرٌ يقول ماذا جرى: الاختفاءُ بلا تفسيرٍ يجعل الطرف الآخر يظنّ أنه أخطأ القراءة --}}
            <div class="cv-gone">
                🚫 حُذفت رسالة{{ $mine ? '' : ' من ' . $other->name }}
            </div>
        @else
            <div class="cv-b">{{ $m->body }}</div>
            @if ($m->att)
                <a class="cv-att" href="{{ route('file.show', $m->att) }}" target="_blank" rel="noopener">📎 مرفق</a>
                <a class="cv-att" href="{{ route('file.show', ['path' => $m->att, 'dl' => 1]) }}" title="تنزيل المرفق">⬇</a>
            @endif
            <div class="cv-meta">
                {{ $m->created_at?->format('H:i') }}
                @if ($mine){{ $m->read_at ? ' ✓✓' : ' ✓' }}@endif
                {{-- أثرُ التحرير ظاهرٌ لطرفَي المحادثة (§22): «عُدّلت» صادقةٌ لا خُفية --}}
                @if ($m->edited_at)<span title="عُدّلت {{ $m->edited_at?->format('Y-m-d H:i') }}">· عُدّلت</span>@endif
                {{-- التحريرُ والسحبُ لصاحب الرسالة وحده — لا يمسّ أحدٌ كلام غيره؛ الحارسُ خادميٌّ في dm.edit/dm.destroy --}}
                @if ($mine)
                    {{-- §22 تعديلُ الرسالة عبر مسارِ dm.edit القائم — إفصاحٌ سطريّ لا مغادرةَ للمحادثة، كنمطِ التفاعل أدناه --}}
                    <details class="inline">
                        <summary class="lnkbtn" aria-label="تعديل الرسالة" title="تعديل">✏️</summary>
                        <form method="POST" action="{{ route('dm.edit', $m->id) }}" class="cv-edit">
                            @csrf
                            <label class="vh" for="dmedit-{{ $m->id }}">نص الرسالة</label>
                            <textarea class="inp" id="dmedit-{{ $m->id }}" name="body" rows="2" maxlength="4000">{{ $m->body }}</textarea>
                            <button class="btn p xs" type="submit">حفظ التعديل</button>
                        </form>
                    </details>
                    <form method="POST" action="{{ route('dm.destroy', $m->id) }}" class="msgdel"
                          data-confirm="سحبُ هذه الرسالة؟ يبقى مكانُها يقول إنها حُذفت.">
                        @csrf @method('DELETE')
                        <button class="lnkbtn" type="submit" aria-label="سحب الرسالة" title="سحب">🚫</button>
                    </form>
                @endif
            </div>
            {{-- §21 تفاعلاتُ الرسالة — على جدول reactions نفسِه، لطرفَي المحادثة --}}
            @php $mReacts = ($dmReactions ?? [])[$m->id] ?? []; @endphp
            <div class="cv-re">
                @foreach ($mReacts as $emoji => $people)
                    <form method="POST" action="{{ route('dm.react', $m->id) }}" class="inline">
                        @csrf<input type="hidden" name="emoji" value="{{ $emoji }}">
                        <button class="cv-emo" type="submit"
                                title="{{ collect($people)->pluck('name')->join('، ') }}">{{ $emoji }} {{ count($people) }}</button>
                    </form>
                @endforeach
                <details class="inline">
                    <summary class="lnkbtn" title="تفاعل" aria-label="تفاعل">☺</summary>
                    <div class="cv-pop">
                        @foreach (\App\Http\Controllers\Web\CommentController::REACTIONS as $e)
                            <form method="POST" action="{{ route('dm.react', $m->id) }}" class="inline">
                                @csrf<input type="hidden" name="emoji" value="{{ $e }}">
                                <button class="lnkbtn" type="submit" aria-label="تفاعل {{ $e }}">{{ $e }}</button>
                            </form>
                        @endforeach
                    </div>
                </details>
            </div>
        @endif
    </div>
@empty
    <div class="empty"><span class="big">✉️</span>ابدأ المحادثة — رسالتك تصل فوراً مع إشعار</div>
@endforelse
