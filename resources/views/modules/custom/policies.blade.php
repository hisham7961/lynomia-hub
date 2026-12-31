{{-- لوحة امتثال السياسة — يتوقع $row (السياسة). نسبة الإقرار على النسخة الحالية --}}
@use('App\Support\Platform\Modules\FieldMask')
@php
    // العدُّ على النسخة الحقيقية، ومن حُجب عنه حقلٌ من حقول الإقرار لا يقرأ ما بُني عليه
    $pcBlind = FieldMask::hidden('policyacks', ['status', 'policyId', 'ver']);
    $pcNoName = FieldMask::hidden('policyacks', 'userId');
    $pcAcks = \App\Models\PolicyAck::where('policy_id', $row->id)->where('ver', (string) ($full ?? $row)->ver)->get();
    $pcDone = $pcAcks->where('status', 'مُقرّة');
    $pcPending = $pcAcks->where('status', 'بانتظار الإقرار');
    $pcNames = \App\Models\User::whereIn('id', $pcAcks->pluck('user_id')->filter())->pluck('name', 'id');
    $pcPct = $pcAcks->count() ? (int) round($pcDone->count() / $pcAcks->count() * 100) : null;
    $pcStale = \App\Models\PolicyAck::where('policy_id', $row->id)
        ->where('status', 'منتهية بتحديث النسخة')->count();
@endphp
<section class="wq-names solo"><h3>امتثال النسخة الحالية ({{ FieldMask::text('policies', 'ver', $row->ver ?: '—') }})</h3>
    @if ($pcBlind)
        <p class="wq-nil">إقرارات هذه السياسة محجوبة عن دورك.</p>
    @elseif ($pcAcks->isEmpty())
        <p class="wq-nil">لا إقرارات على هذه النسخة بعد. @if (FieldMask::hidden('policies', 'ackRequired'))@elseif ($row->ack_required)أنشئ إقراراً من وحدة «إقرارات السياسات» أو اطلب توقيعاً إلكترونياً.@else(«الإقرار مطلوب» غير مفعّل على هذه السياسة.)@endif</p>
    @else
        <p class="wq-count"><b>{{ $pcPct }}٪</b> أقرّ {{ $pcDone->count() }} من {{ $pcAcks->count() }}@if ($pcStale)، و{{ $pcStale }} إقرارات نسخ سابقة@endif</p>
        @if ($pcNoName)<p class="wq-nil">أسماء من أقرّ ومن لم يقرّ محجوبة عن دورك.</p>@else
        <ul>@foreach ($pcPending as $a)<li><b>{{ $pcNames[$a->user_id] ?? (FieldMask::title('policyacks', $a) ?: '؟') }}</b><i>بانتظار إقراره</i></li>@endforeach
            @foreach ($pcDone as $a)<li class="ok"><b>{{ $pcNames[$a->user_id] ?? (FieldMask::title('policyacks', $a) ?: '؟') }}</b><i>أقرّ</i></li>@endforeach</ul>
        @endif
        @if ($pcPending->isEmpty())<p class="wq-nil">لا متخلفين عن هذه النسخة</p>@endif
    @endif</section>
@if (\App\Support\Insights\Duties\Written::governed($row) && isset(\App\Support\Insights\Duties\Written::KINDS[$row->cat]))@include('compliance._written')@endif
