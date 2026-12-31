{{-- لوحةُ قرار طلب الإجازة (الجولة 1 · F5) — أزرارٌ صريحة بدل تحرير السجلّ الخام --}}
@use('App\Support\Platform\Modules\FieldMask')
@php
    // القرارُ يُحسب من الطلب كما هو، فحجبُ حقلٍ لا يُسقط حقَّ صاحبه فيه؛ والمحجوبُ لا يُطبع
    $lvAb = \App\Http\Controllers\Web\LeaveDecisionController::abilities(auth()->user(), $full ?? $row);
@endphp

@if ($lvAb['pending'] && ($lvAb['mgr_approve'] || $lvAb['final_approve'] || $lvAb['reject']))
<section class="pe-decide">
    @if ($row->date_from && $row->date_to)<div class="span"><b>{{ substr((string) $row->date_from, 5, 5) }}</b><i aria-hidden="true"></i><b>{{ substr((string) $row->date_to, 5, 5) }}</b></div>@endif
    <div><h3>بانتظار قرارك</h3>
    <p>
        الحالة الآن: <span class="bdg {{ hub_tone($row->status) }}">{{ FieldMask::text('leaves', 'status', $row->status) }}</span>
        @if ($lvAb['mgr_approve'] && ! $lvAb['final_approve'])، موافقتُك توصيةُ مديرٍ — الاعتمادُ النهائيّ للموارد البشرية @endif</p>
    <form method="post" action="{{ route('leaves.decide', $row->id) }}" class="pe-ask">
        @csrf
        <label style="flex:1;min-width:220px">ملاحظة القرار <span class="sub">(إلزاميّة عند الرفض)</span>
            <input type="text" name="note" maxlength="500" value="{{ old('note') }}" placeholder="مثال: تعارض مع تسليم مشروع الخليج — أجّلها أسبوعاً">
        </label>
        @if ($lvAb['final_approve'])
            <button class="btn" name="decision" value="approve">✅ اعتماد</button>
        @elseif ($lvAb['mgr_approve'])
            <button class="btn" name="decision" value="approve">👍 موافقة المدير</button>
        @endif
        @if ($lvAb['reject'])
            <button class="btn danger" name="decision" value="reject"
                    data-require-field="note" data-require-msg="اكتب سبب الرفض — يقرؤه صاحب الطلب">❌ رفض</button>
        @endif
    </form>
    @error('note')<div class="sub" style="color:var(--coral-ink)">{{ $message }}</div>@enderror
    </div>
</section>
@elseif ($lvAb['self'] && $lvAb['pending'])
<div class="pe-say">🕓 طلبك بانتظار القرار — يقرّر مديرُك ثم الموارد البشرية، وستصلك النتيجة إشعاراً.</div>
@endif
