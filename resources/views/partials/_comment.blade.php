{{-- تعليق واحد + ردوده — يتوقع: $c $users $depth (و$reactions اختيارياً من الصفحة الأم) --}}
@php
    $readers = collect((array) $c->read_by)->reject(fn ($id) => $id === $c->user_id);
    $rnames  = $readers->map(fn ($id) => $users[$id] ?? '؟')->implode('، ');
    $reactions = $reactions ?? \App\Http\Controllers\Web\CommentController::reactionsFor([$c]);
    $myReacts = collect($reactions[$c->id] ?? [])->filter(fn ($rs) => collect($rs)->contains('id', auth()->id()))->keys()->all();
    // الحضور اختياري: تمرّره قناة الفريق، ولا تعرفه شاشات السجلات
    $online = ($presence ?? [])[$c->user_id]['online'] ?? false;
@endphp
<div class="cmt {{ $c->pinned ? 'pin' : '' }} {{ $depth ? 'sub-c' : '' }} {{ $c->user_id === auth()->id() ? 'mine' : '' }}" id="c-{{ $c->id }}">
    <div class="chead">
        <span class="cv-ava {{ 'h-' . \App\Support\Platform\Modules\Face::HUES[crc32((string) $c->user_id) % 8] }}">
            <span>{{ mb_substr($users[$c->user_id] ?? '؟', 0, 1) }}</span>
            @if ($online)
                <i class="onlinedot" title="متصل الآن"><span class="vh">متصل الآن</span></i>
            @endif
        </span>
        <b>{{ $users[$c->user_id] ?? 'مستخدم محذوف' }}</b>
        <span class="sub">{{ $c->created_at?->diffForHumans() }}</span>
        @if ($c->pinned)<span class="bdg wn">📌 مثبّت</span>@endif
        @if ($c->internal ?? false)<span class="bdg" title="ملاحظة بين الفريق — لا تُحتسب رداً على العميل">🔒 داخلية</span>@endif
        @if ($c->resolved_at)<span class="bdg ok" title="حلّه {{ $users[$c->resolved_by] ?? '؟' }}">✔ محلول</span>@endif
        @if ($c->task_id)<a class="bdg ok" href="{{ route('m.show', ['tasks', $c->task_id]) }}">✓ مهمة</a>@endif
        <span class="spacer"></span>
        @if ($readers->count())<span class="sub" title="{{ $rnames }}">👁 {{ $readers->count() }}</span>@endif
    </div>
    <div class="cbody">{{ $c->body }}</div>
    @if ($c->att)
        <a class="sub" href="{{ route('file.show', $c->att) }}" target="_blank" rel="noopener">📎 مرفق</a>
        <a class="sub" href="{{ route('file.show', ['path' => $c->att, 'dl' => 1]) }}" title="تنزيل المرفق">⬇</a>
    @endif
    {{-- التفاعلات: الموجودة تظهر بعدّها، والضغط يضيف أو يزيل --}}
    <div class="cv-re">
        @foreach ($reactions[$c->id] ?? [] as $emoji => $who)
            <form method="POST" action="{{ route('comments.react', $c->id) }}" class="inline">
                @csrf<input type="hidden" name="emoji" value="{{ $emoji }}">
                <button class="cv-emo {{ in_array($emoji, $myReacts, true) ? 'on' : '' }}"
                        title="{{ collect($who)->pluck('name')->implode('، ') }}">{{ $emoji }} {{ count($who) }}</button>
            </form>
        @endforeach
        <details class="inline cv-add">
            <summary class="lnkbtn" title="أضف تفاعلاً" aria-label="أضف تفاعلاً">☺</summary>
            <div class="cv-pop">
                @foreach (\App\Http\Controllers\Web\CommentController::REACTIONS as $e)
                    @continue(isset($reactions[$c->id][$e]) && in_array($e, $myReacts, true))
                    <form method="POST" action="{{ route('comments.react', $c->id) }}" class="inline">
                        @csrf<input type="hidden" name="emoji" value="{{ $e }}">
                        <button class="lnkbtn" aria-label="تفاعل {{ $e }}">{{ $e }}</button>
                    </form>
                @endforeach
            </div>
        </details>
    </div>
    <div class="cacts">
        @if ($depth === 0)
            <details class="creply">
                <summary class="sub">↩ رد</summary>
                <form method="POST" action="{{ route('comments.store') }}">
                    @csrf
                    <input type="hidden" name="module" value="{{ $c->module }}">
                    <input type="hidden" name="record_id" value="{{ $c->record_id }}">
                    <input type="hidden" name="parent_id" value="{{ $c->id }}">
                    <div class="crow">
                        <input class="inp" name="body" required maxlength="4000" placeholder="اكتب رداً…">
                        <button class="btn sm" type="submit">رد</button>
                    </div>
                </form>
            </details>
        @endif
        @php
            // (WP-C.1) رسالةُ قناةٍ: التثبيت/الحلّ لأصحابها ومشرفيها — دورٌ عضويّةٌ لا مصفوفة
            $canPin = match ($c->module) {
                'feed'    => hub_monitor(),
                'channel' => ($channelMod ?? false),
                default   => hub_can(auth()->user(), $c->module, 'e'),
            };
        @endphp
        @if ($canPin)
            <form method="POST" action="{{ route('comments.pin', $c->id) }}">@csrf<button class="lnk sub" type="submit">{{ $c->pinned ? 'فك التثبيت' : '📌 تثبيت' }}</button></form>
        @endif
        {{-- §27 احفظ لاحقاً — مرجعٌ شخصيّ لأيّ رسالة (متاحٌ لمن يراها) --}}
        <form method="POST" action="{{ route('saved.toggle') }}" class="inline">
            @csrf<input type="hidden" name="target_type" value="comment"><input type="hidden" name="target_id" value="{{ $c->id }}">
            <button class="lnk sub" type="submit">🔖 حفظ</button>
        </form>
        {{-- §22 تعديلٌ لصاحب الرسالة (غيرِ المحوَّلة لمهمة) — نموذجٌ يُكشف بلا جافاسكربت --}}
        @if ($c->user_id === auth()->id() && ! $c->task_id)
            <details class="inline">
                <summary class="lnk sub">✏ تعديل</summary>
                <form method="POST" action="{{ route('comments.edit', $c->id) }}">
                    @csrf
                    <label class="vh" for="edit-{{ $c->id }}">تعديل النص</label>
                    <textarea class="inp" id="edit-{{ $c->id }}" name="body" rows="2" maxlength="4000" required>{{ $c->body }}</textarea>
                    <button class="btn sm" type="submit">حفظ التعديل</button>
                </form>
            </details>
        @endif
        @if ($c->user_id === auth()->id() || $canPin)
            <form method="POST" action="{{ route('comments.resolve', $c->id) }}">@csrf<button class="lnk sub" type="submit">{{ $c->resolved_at ? 'إعادة فتح' : '✔ حل' }}</button></form>
        @endif
        @if (! $c->task_id && \App\Support\Access\CompanyAuthority::byRole(auth()->user(), 'tasks', 'a'))
            <form method="POST" action="{{ route('comments.task', $c->id) }}">@csrf<button class="lnk sub" type="submit">→ مهمة</button></form>
        @endif
        @if ($c->user_id === auth()->id() || hub_is_owner())
            <form method="POST" action="{{ route('comments.destroy', $c->id) }}" data-confirm="حذف التعليق؟">@csrf @method('DELETE')<button class="lnk sub" type="submit">حذف</button></form>
        @endif
    </div>
    @if ($depth === 0 && $c->relationLoaded('replies'))
        @foreach ($c->replies as $r)
            @include('partials._comment', ['c' => $r, 'users' => $users, 'depth' => 1])
        @endforeach
    @endif
</div>
