{{-- قسم التعليقات — يتوقع: $cModule $cRecordId $comments $users (id=>name)
     واختيارياً (رسائلُ قناةٍ · WP-C.1): $cConversationId · $cCanPost · $cChannelMod --}}
@php $reactions = \App\Http\Controllers\Web\CommentController::reactionsFor($comments); @endphp
<div class="card tk-talk" id="comments">
    <h3>{{ isset($cConversationId) ? 'الرسائل' : 'التعليقات' }} <span class="bdg g">{{ $comments->count() }}</span></h3>

    {{-- قائمةُ الرسائل في حاويةٍ خاصّة كي يُلحِقَ الاستطلاعُ التدريجيّ (§39) الجديدَ
         قبل الناشر لا بعده — لا يمسّ عرضَ السجلات (حاويةٌ فارغةٌ حيث لا استطلاع) --}}
    <div id="cmt-list">
    @forelse ($comments as $c)
        @include('partials._comment', ['c' => $c, 'users' => $users, 'depth' => 0,
            'channelMod' => $cChannelMod ?? false])
    @empty
        <div class="tk-hint">لا تعليقات بعد — كن أول من يعلّق</div>
    @endforelse
    </div>

    @if ($cCanPost ?? true)
    <form method="POST" action="{{ route('comments.store') }}" enctype="multipart/form-data" class="cform">
        @csrf
        <input type="hidden" name="module" value="{{ $cModule }}">
        <input type="hidden" name="record_id" value="{{ $cRecordId }}">
        @isset($cConversationId)<input type="hidden" name="conversation_id" value="{{ $cConversationId }}">@endisset
        <textarea class="inp" name="body" rows="2" required maxlength="4000"
                  aria-label="{{ isset($cConversationId) ? 'رسالة' : 'تعليق' }}" placeholder="{{ isset($cConversationId) ? 'اكتب رسالة' : 'اكتب تعليقاً' }}… استخدم @الاسم لذكر زميل"></textarea>
        <div class="crow">
            @include('partials.mention_pick')
            <input class="inp" type="file" name="att" title="مرفق (اختياري)">
            @if ($cModule === 'tickets')
                {{-- الملاحظة الداخلية لا تُحتسب «أول رد» في مؤشرات الاتفاقية --}}
                <label class="chk" title="ملاحظة بين الفريق — لا تُحتسب رداً على العميل في مؤشرات SLA">
                    <input type="checkbox" name="internal" value="1"> 🔒 ملاحظة داخلية
                </label>
            @endif
            <button class="btn p sm" type="submit">نشر</button>
        </div>
        @error('body')<div class="err">{{ $message }}</div>@enderror
    </form>
    @endif
</div>
