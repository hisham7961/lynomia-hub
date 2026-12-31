{{-- بطاقةُ SLA على التذكرة (الجولة 1 · F33): الخرقُ كان محسوباً في hub_sla ولا يظهر لأحد --}}
@use('App\Support\Platform\Modules\FieldMask')
@php $tkSla = hub_sla($full ?? $row); $tkNoSt = FieldMask::hidden('tickets', 'status'); @endphp
@if (FieldMask::hidden('tickets', 'priority'))
<section class="pe-sla"><h3>اتفاقية مستوى الخدمة</h3>
    <div class="sub">المهلةُ من أولوية التذكرة، والأولويةُ محجوبةٌ عن دورك.</div></section>
@else
@php
    // ساعتان: كم مضى من مهلة الردّ ومهلة الحلّ منذ فُتحت التذكرة
    $tkT0 = \Illuminate\Support\Carbon::parse($row->created_at);
    $tkGo = function ($due, $end) use ($tkT0) { $all = max(1, abs($tkT0->diffInMinutes($due))); return (int) min(100, max(0, round($tkT0->diffInMinutes($end, false) / $all * 100))); };
    $tkP1 = $tkGo($tkSla['respDue'], $tkSla['respPending'] ? now() : $tkSla['respAt']); $tkP2 = $tkSla['resPending'] ? $tkGo($tkSla['resDue'], now()) : 100;
@endphp
<section class="pe-sla {{ ($tkSla['resLate'] && $tkSla['resPending'] && ! $tkNoSt) ? 'late' : '' }}">
    <h3>اتفاقية مستوى الخدمة <small>{{ $tkSla['policy'] }}</small></h3>
    <div class="clocks">
        <div class="ck {{ $tkSla['respLate'] ? 'bad' : ($tkSla['respPending'] ? 'wn' : 'ok') }}"><i style="--v:{{ $tkP1 }}" aria-hidden="true"></i><div>
            <h4>الاستجابة الأولى</h4>
            @if ($tkSla['respPending'])
                <span class="bdg {{ $tkSla['respLate'] ? 'bad' : 'wn' }}">{{ $tkSla['respLate'] ? 'متجاوزة — لا ردّ بعد' : 'بانتظار أول ردّ' }}</span>
                <div class="sub">الموعد: {{ $tkSla['respDue']->format('Y-m-d H:i') }}</div>
            @else
                <span class="bdg {{ $tkSla['respLate'] ? 'wn' : 'ok' }}">{{ $tkSla['respLate'] ? 'رُدّ متأخراً' : 'ضمن المهلة' }}</span>
                <div class="sub">{{ $tkSla['respAt']->format('Y-m-d H:i') }}</div>
            @endif
        </div></div>
        <div class="ck {{ $tkNoSt ? '' : ($tkSla['resLate'] ? 'bad' : ($tkSla['resPending'] ? 'wn' : 'ok')) }}"><i style="--v:{{ $tkNoSt ? 0 : $tkP2 }}" aria-hidden="true"></i><div>
            <h4>الحلّ</h4>
            @if ($tkNoSt)
                <div class="sub">الموعد: {{ $tkSla['resDue']->format('Y-m-d H:i') }}</div>
                <span class="bdg g">حالة التذكرة محجوبة عن دورك</span>
            @elseif ($tkSla['resPending'])
                @if ($tkSla['resLate'])
                    {{-- عددٌ صحيح: diffInDays تعيد كسراً عشريّاً خاماً («10.717323502569 يوماً» — الجولة 2 · G2) --}}
                    @php $tkOver = max(1, (int) $tkSla['resDue']->diffInDays(now())); @endphp
                    <span class="bdg bad">متجاوزة الحلّ منذ {{ $tkOver }} {{ $tkOver > 2 ? 'أيام' : 'يوم' }}</span>
                @else
                    <span class="bdg g">الموعد {{ $tkSla['resDue']->format('Y-m-d H:i') }}</span>
                @endif
            @else
                <span class="bdg {{ $tkSla['resLate'] ? 'wn' : 'ok' }}">{{ $tkSla['resLate'] ? 'حُلّت متأخرة' : 'حُلّت ضمن المهلة' }}</span>
            @endif
        </div></div>
        @if (is_array($row->meta ?? null) && ! empty($row->meta['sla_escalated_at']))
            <div><h4>التصعيد</h4><span class="bdg wn">📣 صُعّدت للمسنَد إليه ومديره — {{ substr((string) $row->meta['sla_escalated_at'], 0, 16) }}</span></div>
        @endif
    </div>
</section>
@endif
