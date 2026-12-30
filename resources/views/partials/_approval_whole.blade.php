{{-- تحت صفِّه في جدول «الحالية والمطلوبة»: ما قصّته الخانةُ يُقرأ كاملاً، ولا يُعتمد ما لم يُعرض.
     مفتوحٌ ما دام القرارُ منتظَراً من القارئ، ومطويٌّ بعده — يتوقع: $label و$cur و$new و$open --}}
@if (max(mb_strlen($cur), mb_strlen($new)) > 60)
<tr><td colspan="3"><details @if ($open) open @endif>
    <summary>{{ $label }}: القيمتان كاملتين</summary>
    <p class="sub">القيمة الحالية</p><div class="wq-body" style="font-weight:400">{{ $cur }}</div>
    <p class="sub">القيمة المطلوبة</p><div class="wq-body" style="font-weight:400">{{ $new }}</div>
</details></td></tr>
@endif
