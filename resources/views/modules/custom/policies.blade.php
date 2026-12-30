{{-- لوحة امتثال السياسة — يتوقع $row (السياسة). نسبة الإقرار على النسخة الحالية --}}
@php
    $pcAcks = \App\Models\PolicyAck::where('policy_id', $row->id)->where('ver', (string) $row->ver)->get();
    $pcDone = $pcAcks->where('status', 'مُقرّة');
    $pcPending = $pcAcks->where('status', 'بانتظار الإقرار');
    $pcNames = \App\Models\User::whereIn('id', $pcAcks->pluck('user_id')->filter())->pluck('name', 'id');
    $pcPct = $pcAcks->count() ? (int) round($pcDone->count() / $pcAcks->count() * 100) : null;
    $pcStale = \App\Models\PolicyAck::where('policy_id', $row->id)
        ->where('status', 'منتهية بتحديث النسخة')->count();
@endphp
<section class="wq-names solo"><h3>امتثال النسخة الحالية ({{ $row->ver ?: '—' }})</h3>
    @if ($pcAcks->isEmpty())
        <p class="wq-nil">لا إقرارات على هذه النسخة بعد. @if ($row->ack_required)أنشئ إقراراً من وحدة «إقرارات السياسات» أو اطلب توقيعاً إلكترونياً.@else(«الإقرار مطلوب» غير مفعّل على هذه السياسة.)@endif</p>
    @else
        <p class="wq-count"><b>{{ $pcPct }}٪</b> أقرّ {{ $pcDone->count() }} من {{ $pcAcks->count() }}@if ($pcStale)، و{{ $pcStale }} إقرارات نسخ سابقة@endif</p>
        <ul>@foreach ($pcPending as $a)<li><b>{{ $pcNames[$a->user_id] ?? ($a->title ?: '؟') }}</b><i>بانتظار إقراره</i></li>@endforeach
            @foreach ($pcDone as $a)<li class="ok"><b>{{ $pcNames[$a->user_id] ?? ($a->title ?: '؟') }}</b><i>أقرّ</i></li>@endforeach</ul>
        @if ($pcPending->isEmpty())<p class="wq-nil">لا متخلفين عن هذه النسخة</p>@endif
    @endif</section>
@if (\App\Support\Insights\Duties\Written::governed($row) && isset(\App\Support\Insights\Duties\Written::KINDS[$row->cat]))@include('compliance._written')@endif
