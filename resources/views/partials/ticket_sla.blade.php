{{-- بطاقة SLA على صفحة التذكرة — يتوقع: $row (Ticket) --}}
@use('App\Support\Platform\Modules\FieldMask')
@php $s = hub_sla($row); $sNoP = FieldMask::hidden('tickets', 'priority'); $sNoSt = FieldMask::hidden('tickets', 'status'); @endphp
<div class="card">
    <h3>⏱ اتفاقية مستوى الخدمة (SLA) <span class="bdg g">{{ $sNoP ? FieldMask::TEXT : $s['policy'] }}</span></h3>
    @if ($sNoP)
        <div class="sub">المهلةُ من أولوية التذكرة، والأولويةُ محجوبةٌ عن دورك.</div>
    @else
    <div class="cards" style="margin-bottom:0">
        <div class="stat">
            <span class="ico">⚡</span>
            @if (! $s['respPending'])
                <b class="{{ $s['respLate'] ? 'txt-bad' : '' }}">{{ $s['respLate'] ? 'متأخر' : 'في الوقت ✓' }}</b>
                <span>أول رد: {{ $s['respAt']->diffForHumans($row->created_at, true) }} من الفتح</span>
            @elseif ($s['respLate'])
                <b class="txt-bad">⏰ متجاوزة</b><span>كان الموعد {{ $s['respDue']->diffForHumans() }} — ردّ الآن بتعليق</span>
            @else
                <b>{{ now()->diffForHumans($s['respDue'], true) }}</b><span>متبقٍ للرد الأول (بتعليق أدناه)</span>
            @endif
        </div>
        <div class="stat">
            <span class="ico">🏁</span>
            @if ($sNoSt)
                <b>{{ $s['resDue']->format('Y-m-d H:i') }}</b><span>موعد الحل، وحالة التذكرة محجوبة عن دورك</span>
            @elseif (! $s['resPending'])
                <b class="{{ $s['resLate'] ? 'txt-bad' : '' }}">{{ $s['resLate'] ? 'حُلّت متأخرة' : 'حُلّت في الوقت ✓' }}</b>
                <span>زمن الحل: {{ $s['resAt']->diffForHumans($row->created_at, true) }}</span>
            @elseif ($s['resLate'])
                <b class="txt-bad">🚨 متجاوزة</b><span>كان موعد الحل {{ $s['resDue']->diffForHumans() }}</span>
            @else
                <b>{{ now()->diffForHumans($s['resDue'], true) }}</b><span>متبقٍ للحل (الإغلاق يوقف العداد)</span>
            @endif
        </div>
    </div>
    @endif
</div>
