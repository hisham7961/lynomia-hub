@use('App\Support\Platform\Modules\FieldMask')
{{-- ترحيل/إلغاء حركة المخزون — يتوقع $row (الحركة) --}}
@php
    $mvMeta = (array) ($row->meta ?? []);
    $mvPosted = ! empty($mvMeta['posted_at']);
    $mvCanE = hub_can(auth()->user(), 'stockmv', 'e');
    // مقدارُ التحريك كميّةُ الحركة نفسُها، وفي الجرد فرقُها عن رصيد الصنف
    $mvNoQty = FieldMask::hidden('stockmv', 'qty') || FieldMask::hidden('stock', 'qty');
@endphp
@if ($mvCanE && FieldMask::hidden('stockmv', 'status'))
<section class="wq-box wq-valve"><h4>ترحيل الحركة</h4><p>حالةُ الحركة {{ FieldMask::TEXT }}، فلا تُرحَّل ولا تُلغى من هنا.</p></section>
@elseif ($mvCanE && $row->status !== 'ملغاة')
<section class="wq-box wq-valve {{ $mvPosted ? 'on' : '' }}"><h4>ترحيل الحركة</h4>
        <p>@if ($mvPosted)مُرحَّلة، تحرّك الرصيد{{ $mvNoQty ? '، ومقدارُه ' . FieldMask::TEXT : ' بمقدار ' }}@unless ($mvNoQty)<b class="mono">{{ $mvMeta['delta'] ?? '' }}</b>@endunless. الإلغاء يعكس الأثر.@else مسودة — لا أثر لها على الرصيد حتى تُرحَّل.@endif</p>
        <div class="wq-do">
        @unless ($mvPosted)
            <form method="POST" action="{{ route('stockmv.act', $row->id) }}">@csrf<input type="hidden" name="do" value="confirm"><button class="btn p">رحّل الحركة</button></form>
        @endunless
            <form method="POST" action="{{ route('stockmv.act', $row->id) }}">@csrf<input type="hidden" name="do" value="cancel"><button class="btn ghost sm">{{ $mvPosted ? 'ألغِ واعكس الأثر' : 'إلغاء الحركة' }}</button></form>
        </div></section>
@endif
