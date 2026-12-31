{{-- أعلى درجةٍ تُرسَل إلى المزوّد (C-013). $new: مزوّدٌ يُضاف الآن فيلزمه اختيار، وغيرُه يبقى «لم يُحدَّد». وقبل هجرته لا يُعرض ما لا يُحفظ --}}
@php($LV = \App\Support\Ai\Privacy\Classification::class)
@if (\App\Support\Ai\Privacy\OutboundPolicy::ready())
<label class="fld">
    <span>أعلى درجة تُرسَل إليه@if ($new)<b class="req">*</b>@endif</span>
    <select name="max_classification" @required($new)>
        <option value="">{{ $new ? 'اختر الدرجة' : 'لم يُحدَّد: يستقبل كل شيء' }}</option>
        @foreach ($LV::LABELS as $k => $l)
            <option value="{{ $k }}" @selected($now === $k)>{{ $l }}</option>
        @endforeach
    </select>
    <small class="mut">ما فوقها لا يخرج من الخادم إلى هذا المزوّد، ويُستعمل غيره إن وُجد. <a href="{{ route('ai.levels') }}">ما في كل درجة</a></small>
</label>
<label class="fld">
    <span><input type="checkbox" name="is_local" value="1" @checked($local)> يعمل على خادم داخل الشركة</span>
    <small class="mut">وصف لا يرفع السقف ولا يخفضه.</small>
</label>
@endif
