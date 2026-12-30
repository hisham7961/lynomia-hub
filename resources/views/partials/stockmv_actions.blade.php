{{-- ترحيل/إلغاء حركة المخزون — يتوقع $row (الحركة) --}}
@php
    $mvMeta = (array) ($row->meta ?? []);
    $mvPosted = ! empty($mvMeta['posted_at']);
    $mvCanE = hub_can(auth()->user(), 'stockmv', 'e');
@endphp
@if ($mvCanE && $row->status !== 'ملغاة')
<section class="wq-box wq-valve {{ $mvPosted ? 'on' : '' }}"><h4>ترحيل الحركة</h4>
        <p>@if ($mvPosted)مُرحَّلة، تحرّك الرصيد بمقدار <b class="mono">{{ $mvMeta['delta'] ?? '' }}</b>. الإلغاء يعكس الأثر.@else مسودة — لا أثر لها على الرصيد حتى تُرحَّل.@endif</p>
        <div class="wq-do">
        @unless ($mvPosted)
            <form method="POST" action="{{ route('stockmv.act', $row->id) }}">@csrf<input type="hidden" name="do" value="confirm"><button class="btn p">رحّل الحركة</button></form>
        @endunless
            <form method="POST" action="{{ route('stockmv.act', $row->id) }}">@csrf<input type="hidden" name="do" value="cancel"><button class="btn ghost sm">{{ $mvPosted ? 'ألغِ واعكس الأثر' : 'إلغاء الحركة' }}</button></form>
        </div></section>
@endif
