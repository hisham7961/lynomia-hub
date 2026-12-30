@extends('layouts.app')
@section('title', $conv->title ?: 'قناة')
@section('content')
@php
    use App\Models\Conversation;
    $roleLabels = ['owner' => 'مالك', 'moderator' => 'مشرف', 'member' => 'عضو', 'guest' => 'ضيف'];
    // من أستطيع تعديلَ دورِه: المالكُ الجميعَ، والمشرفُ من دونه رتبةً فقط (كالخادم)
    $myRank = Conversation::roleRank($role);
@endphp

<div class="tk-top">
    <div class="cv-ttl2">
        @if (($isGroup ?? false))
            @php $gnames = $members->where('user_id', '!=', auth()->id())->map(fn ($m) => $m->user?->name)->filter()->take(4)->implode('، '); @endphp
            <h2>👥 {{ $conv->title ?: ($gnames ?: 'مجموعة') }}</h2>
        @else
            <h2># {{ $conv->title ?: 'قناة' }}</h2>
        @endif
        <div class="sub">
            @if (($isGroup ?? false))
                <span class="bdg">🔒 مجموعةٌ خاصّة</span>
            @elseif (in_array($conv->audience, ['client', 'both'], true))
                <span class="bdg wn">👥 يبلغها العميل عبر بوابته</span>
            @else
                <span class="bdg">🔒 قناةٌ داخليّة</span>
            @endif
            · {{ $members->count() }} عضواً · دورُك: {{ $roleLabels[$role] ?? $role }}
        </div>
    </div>
    <div class="cv-tools">
        {{-- §16 تفضيلُ إشعارِ القناةِ لعضوها — كلُّ عضوٍ يضبط تفضيلَه وحده --}}
        @php $myPref = optional($members->firstWhere('user_id', auth()->id()))->effectiveNotifyPref() ?? 'all'; @endphp
        <form method="POST" action="{{ route('conversations.notify', $conv->id) }}" class="inline">
            @csrf
            <label class="vh" for="conv-notify">إشعارات القناة</label>
            <select class="inp sm" id="conv-notify" name="pref" data-submit-on-change title="إشعارات القناة">
                <option value="all" @selected($myPref === 'all')>🔔 كل الإشعارات</option>
                <option value="mentions" @selected($myPref === 'mentions')>@ الإشارات فقط</option>
                <option value="muted" @selected($myPref === 'muted')>🔕 مكتومة</option>
            </select>
            <noscript><button class="btn sm" type="submit">حفظ</button></noscript>
        </form>
        {{-- §15 نجمةُ المفضّلة الشخصيّة --}}
        @php $isFav = optional($members->firstWhere('user_id', auth()->id()))->isFavorite(); @endphp
        <form method="POST" action="{{ route('conversations.favorite', $conv->id) }}" class="inline">
            @csrf<button class="cv-star" type="submit" aria-pressed="{{ $isFav ? 'true' : 'false' }}" title="{{ $isFav ? 'إزالةٌ من المفضّلة' : 'إضافةٌ للمفضّلة' }}">{{ $isFav ? '⭐' : '☆' }}</button>
        </form>
        {{-- §14 أرشفةُ القناةِ لمالكها --}}
        @if ($role === 'owner')
            <form method="POST" action="{{ route('conversations.archive', $conv->id) }}" class="inline" data-confirm="أرشفةُ القناة؟ تختفي من القوائم النشطة ويبقى تاريخُها.">
                @csrf<button class="btn ghost sm" type="submit" title="أرشفة">🗄️ أرشفة</button>
            </form>
        @endif
        <a class="btn ghost sm" href="{{ route('conversations.index') }}">← كل القنوات</a>
    </div>
</div>

@if (session('ok'))<div class="note ok">{{ session('ok') }}</div>@endif
@if (session('err'))<div class="note wn">{{ session('err') }}</div>@endif
@if ($errors->any())<div class="note wn">{{ $errors->first() }}</div>@endif

<div class="cv-room">
    <div class="cv-thread tk-room cv-body">
        {{-- §7 تحذيرُ الجمهور — غرفةٌ/قناةٌ يبلغها العميل: لا يُخطئ أحدٌ فيكتب سرّاً داخليّاً.
             العزلُ فيزيائيٌّ صلبٌ (§9 صفّان لا علامةُ رسالة)؛ التحذيرُ تمييزٌ عرضيٌّ فوقه. --}}
        @if (! ($isGroup ?? false) && in_array($conv->audience, ['client', 'both'], true))
            <div class="cv-note">👥 <b>هذه المحادثةُ يبلغها العميل عبر بوابته.</b>
                كلُّ ما يُكتب هنا يراه — لا تُدرِج تكلفةً أو ملاحظةً داخليّة.</div>
        @endif
        {{-- قائمةُ الرسائل: نفسُ محرّك التعليقات (comments) عبر conversation_id --}}
        @include('partials.comments', [
            'cModule'         => 'channel',
            'cRecordId'       => $conv->id,
            'cConversationId' => $conv->id,
            'cCanPost'        => $canPost,
            'cChannelMod'     => $canManage,
            'comments'        => $messages,
            'users'           => $users,
        ])
        {{-- مؤشّرُ الكتابةِ العابر — يُملأ حيّاً من النبضة، ويختفي عند غيابِ الإشارة --}}
        <div class="cv-typing" id="conv-typing" hidden aria-live="polite"></div>
    </div>

    <aside class="cv-crew">
        <h3>الأعضاء <span class="bdg g">{{ $members->count() }}</span></h3>
        @foreach ($members as $m)
            @php $canEditThis = $canManage && ($role === 'owner' || Conversation::roleRank($m->role) < $myRank); @endphp
            <div class="cv-p">
                <span class="cv-ava {{ 'h-' . \App\Support\Platform\Modules\Face::HUES[crc32((string) $m->user_id) % 8] }}"><span>{{ mb_substr($m->user?->name ?? '؟', 0, 1) }}</span></span>
                <b>{{ $m->user?->name ?? 'مستخدم محذوف' }}</b>
                @if ($canEditThis)
                    {{-- تعديلُ الدور: بابُ conversations.member.role — الخادمُ يفرض الحدود --}}
                    <form method="POST" action="{{ route('conversations.member.role', $conv->id) }}" class="inline">
                        @csrf<input type="hidden" name="user_id" value="{{ $m->user_id }}">
                        <select class="inp sm" name="role" data-submit-on-change title="تعديلُ الدور" aria-label="دور {{ $m->user?->name }}">
                            <option value="member" @selected($m->role === 'member')>عضو</option>
                            <option value="guest" @selected($m->role === 'guest')>ضيف</option>
                            @if ($role === 'owner')
                                <option value="moderator" @selected($m->role === 'moderator')>مشرف</option>
                                <option value="owner" @selected($m->role === 'owner')>مالك</option>
                            @endif
                        </select>
                    </form>
                @else
                    <span class="bdg {{ $m->isOwner() ? 'ok' : '' }}">{{ $roleLabels[$m->role] ?? $m->role }}</span>
                @endif
                @if ($canManage)
                    <form method="POST" action="{{ route('conversations.member.remove', $conv->id) }}"
                          data-confirm="إزالةُ العضو؟" class="inline">
                        @csrf<input type="hidden" name="user_id" value="{{ $m->user_id }}">
                        <button class="lnkbtn" type="submit" title="إزالة" aria-label="إزالة {{ $m->user?->name }}">✕</button>
                    </form>
                @endif
            </div>
        @endforeach

        @if (($isGroup ?? false))
            {{-- §35 مجموعة: الإضافةُ تُنشئ مجموعةً جديدة (حفظُ الجمهور التاريخيّ) --}}
            @php
                // مرشّحو الإضافة — كلُّ من ليس عضواً بعد (غيرُ محدَّدٍ ابتداءً)
                $forkCands = [];
                foreach ($users as $uid => $name) {
                    if (! $members->contains('user_id', $uid)) $forkCands[(string) $uid] = $name;
                }
            @endphp
            <form method="POST" action="{{ route('groups.fork', $conv->id) }}" class="cv-addf">
                @csrf
                @include('partials.participant_picker', [
                    'candidates' => $forkCands,
                    'pickerId'   => 'grp-fork',
                    'label'      => 'إضافةُ مشاركين',
                    'emptyHint'  => 'لا زملاءَ آخرين لإضافتهم.',
                ])
                {{-- تفسيرٌ عربيٌّ صريحٌ لدلالةِ الفرع الآمن (§16) — بلا مصطلحاتٍ تقنيّة --}}
                <div class="tk-hint">سيتم إنشاء مجموعةٍ جديدةٍ بالمشاركين المضافين، ولن تظهر لهم الرسائلُ السابقة.</div>
                <button class="btn sm" type="submit">مجموعةٌ جديدةٌ بالمُضافين</button>
            </form>
            <form method="POST" action="{{ route('groups.leave', $conv->id) }}" class="cv-addf" data-confirm="مغادرةُ المجموعة؟">
                @csrf<button class="lnk sub" type="submit">↩ مغادرةُ المجموعة</button>
            </form>
        @elseif ($canManage)
            <form method="POST" action="{{ route('conversations.member.add', $conv->id) }}" class="cv-addf">
                @csrf
                <label class="lbl" for="cv-addm">إضافةُ عضو</label>
                <select class="inp" id="cv-addm" name="user_id" required>
                    <option value="">— اختر مستخدماً —</option>
                    @foreach ($users as $uid => $name)
                        @unless ($members->contains('user_id', $uid))
                            <option value="{{ $uid }}">{{ $name }}</option>
                        @endunless
                    @endforeach
                </select>
                <select class="inp" name="role" aria-label="دورُ العضو الجديد">
                    <option value="member">عضو (يقرأ ويكتب)</option>
                    <option value="guest">ضيف (يقرأ فقط)</option>
                    @if ($role === 'owner')
                        <option value="moderator">مشرف (يدير الأعضاء)</option>
                        <option value="owner">مالك</option>
                    @endif
                </select>
                <button class="btn sm" type="submit">إضافة</button>
            </form>
        @endif
    </aside>
</div>

{{-- §39 الاستطلاعُ التدريجيّ — رسائلُ القناةِ الجديدةُ منذ مؤشّرٍ بلا إعادةِ جلبِ الخيط.
     ومؤشّرُ الكتابةِ العابر (Typing): يُلمِّح عند إدخالِ حقلِ الناشر ويُعرَض في النبضة. --}}
<div hidden data-collab-poll data-kind="channel" data-target="cmt-list"
     data-poll-url="{{ route('conversations.since', $conv->id) }}" data-cursor="{{ $sinceCursor ?? '' }}"
     @if ($canPost)
        data-typing-url="{{ route('conversations.typing', $conv->id) }}" data-composer="#comments .cform textarea[name=body]"
        data-typing-box="conv-typing" data-csrf="{{ csrf_token() }}"
     @endif>
<script src="{{ asset('js/collab-poll.js') }}?v={{ config('hub.version') }}" defer></script>

@endsection
