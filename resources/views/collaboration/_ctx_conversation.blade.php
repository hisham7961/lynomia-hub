{{-- لوحُ السياق لقناةٍ/مجموعة — مشاركون · مثبّتات · ملفّات · سياقُ السجلّ.
     كلُّها من نفسِ الحاوية (لا استعلامٌ عبر حاويةٍ أخرى) — الصلاحيةُ حُسمت في الحارس. --}}
@php $roleLabels = ['owner' => 'مالك', 'moderator' => 'مشرف', 'member' => 'عضو', 'guest' => 'ضيف']; @endphp

@if (! empty($record))
    <div class="cx-ctxsec">
        <div class="cx-ctxh">🔗 سياقُ السجلّ</div>
        <a class="btn ghost sm" href="{{ $record['url'] }}">
            {{ $record['label'] }} #{{ $record['id'] }} ⤢
        </a>
    </div>
@endif

<div class="cx-ctxsec">
    <div class="cx-ctxh">👥 المشاركون <span class="bdg g">{{ $members->count() }}</span></div>
    @foreach ($members as $m)
        <div class="cv-p">
            <span class="ava sm">{{ mb_substr($m->user?->name ?? '؟', 0, 1) }}</span>
            <b>{{ $m->user?->name ?? 'مستخدم محذوف' }}</b>
            <span class="bdg {{ $m->isOwner() ? 'ok' : '' }}">{{ $roleLabels[$m->role] ?? $m->role }}</span>
        </div>
    @endforeach
    @if ($canManage)
        <a class="sub" href="{{ route('conversations.show', $conv->id) }}">⚙ إدارةُ الأعضاء</a>
    @endif
</div>

{{-- §15/§16 إدارةُ المجموعةِ اليوميّةُ داخلَ المركز: التنبيهات · إضافةُ أشخاصٍ (فرعٌ آمن) · المغادرة.
     لا مصطلحاتٍ تقنيّة (Fork/GroupDm) في نصّ المستخدم. القناةُ تُدار من صفحتها المعتادة. --}}
@if (($isGroup ?? false))
    @if (hub_has_col('conversation_members', 'notify_pref'))
        @php $myPref = optional($members->firstWhere('user_id', auth()->id()))->notify_pref ?? 'all'; @endphp
        <div class="cx-ctxsec">
            <div class="cx-ctxh">🔔 التنبيهات</div>
            <form method="POST" action="{{ route('conversations.notify', $conv->id) }}">
                @csrf
                <select class="inp" name="pref" data-submit-on-change aria-label="تفضيلُ تنبيهاتِ المجموعة">
                    <option value="all" @selected($myPref === 'all')>كلُّ الرسائل</option>
                    <option value="mentions" @selected($myPref === 'mentions')>الإشاراتُ إليّ فقط</option>
                    <option value="muted" @selected($myPref === 'muted')>كتمُ المجموعة</option>
                </select>
                <noscript><button class="btn ghost xs">حفظ</button></noscript>
            </form>
        </div>
    @endif

    <div class="cx-ctxsec">
        <div class="cx-ctxh">➕ إضافةُ أشخاص</div>
        @if (count($addCandidates ?? []))
            <details class="cx-addppl">
                <summary class="btn ghost sm">إضافةُ أشخاصٍ للمجموعة…</summary>
                <form method="POST" action="{{ route('groups.fork', $conv->id) }}">
                    @csrf
                    <input type="hidden" name="origin" value="collab">
                    @include('partials.participant_picker', [
                        'candidates' => $addCandidates,
                        'pickerId'   => 'ctx-fork',
                        'label'      => 'من تضيف؟',
                        'emptyHint'  => 'لا زملاءَ آخرين لإضافتهم.',
                    ])
                    <div class="sub">سيتم إنشاءُ مجموعةٍ جديدةٍ بالمشاركين المضافين، ولن تظهر لهم الرسائلُ السابقة.</div>
                    <button class="btn sm" type="submit">إنشاءُ مجموعةٍ موسَّعة</button>
                </form>
            </details>
        @else
            <div class="sub">لا زملاءَ آخرين لإضافتهم.</div>
        @endif
    </div>

    <div class="cx-ctxsec">
        <form method="POST" action="{{ route('groups.leave', $conv->id) }}" data-confirm="مغادرةُ المجموعة؟">
            @csrf<button class="lnk sub" type="submit">↩ مغادرةُ المجموعة</button>
        </form>
    </div>
@endif

<div class="cx-ctxsec">
    <div class="cx-ctxh">📌 المثبّتات <span class="bdg g">{{ $pins->count() }}</span></div>
    @forelse ($pins as $p)
        {{-- تصفّحُ المثبّتات: من ثبّت ومتى، والقفزُ إلى الرسالة (§28) --}}
        <a class="cx-pin" href="{{ route('conversations.show', $conv->id) }}#c-{{ $p->id }}">
            <div class="sub">{{ $p->user?->name ?? '؟' }} · {{ $p->pinned_at?->diffForHumans() ?? $p->created_at?->diffForHumans() }}</div>
            <div>{{ \Illuminate\Support\Str::limit($p->body, 90) }}</div>
        </a>
    @empty
        <div class="sub">لا مثبّتاتٍ بعد.</div>
    @endforelse
</div>

<div class="cx-ctxsec">
    <div class="cx-ctxh">📎 الملفّات <span class="bdg g">{{ $files->count() }}</span></div>
    @forelse ($files as $f)
        <div class="cv-f">
            <a class="sub"
               href="{{ route('file.show', $f->att) }}" target="_blank" rel="noopener" title="{{ basename($f->att) }}">📎 {{ basename($f->att) }}</a>
            <span class="sub mono">{{ $f->user?->name ?? '؟' }}</span>
        </div>
    @empty
        <div class="sub">لا ملفّاتٍ بعد.</div>
    @endforelse
</div>
