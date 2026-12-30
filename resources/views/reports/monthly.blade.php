@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'الحضور الشهري')
@section('content')
@php $xNight = hub_export_blocked_now(['attend', 'hr']); @endphp
@php
    $m = \Illuminate\Support\Carbon::parse($month . '-01');
    $prev = $m->copy()->subMonth()->format('Y-m');
    $next = $m->copy()->addMonth()->format('Y-m');
    $agg = ['present'=>0,'leave'=>0,'absent'=>0,'unexcused'=>0,'missing'=>0,'absence_report'=>0,'missing_out'=>0,'invalid_span'=>0,'hours'=>0.0,'reported'=>0];
    foreach ($rows as $r) { foreach (['present','leave','absent','unexcused','missing','absence_report','missing_out','invalid_span','reported'] as $k) $agg[$k]+=($r['totals'][$k] ?? 0); $agg['hours']+=$r['totals']['attendance_hours']; }
    // عددٌ حُجب أصلُه عن الدور يُكتب «محجوب» في الخانة وفي مجموعها، لا «—» ولا صفراً
    $cell = fn ($n, $shown = null) => $n === null ? 'محجوب' : ($n ? ($shown ?? $n) : '—');
    $sum = fn (string $part, $shown) => $mask->hides($part) ? 'محجوب' : $shown;
@endphp
<div class="hero">
    <div>
        <h2>🗓️ الحضور الشهري <span class="sub mono">{{ $month }}</span></h2>
        <div class="sub">سجلُّ الحضور والأثرِ المحتسَب لكلِّ موظف — للمحاسبة والاعتماد.</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <a class="btn ghost sm" href="{{ route('reports.monthly', ['month'=>$prev]) }}">‹ {{ $prev }}</a>
        <form method="get" style="display:inline"><input aria-label="الشهر" type="month" name="month" value="{{ $month }}" data-submit-on-change></form>
        <a class="btn ghost sm" href="{{ route('reports.monthly', ['month'=>$next]) }}">{{ $next }} ›</a>
        @if ($canExport)
            <a class="btn ghost sm" @if ($xNight) title="{{ 'نقل الملفات ممنوع خارج وقت العمل — يعود متاحاً مع بداية الدوام' }}" @endif href="{{ route('reports.monthly.export', ['month'=>$month]) }}"
               title="صفٌّ لكلِّ يومٍ مسجَّل — التفصيلُ اليوميّ">⬇️ تصدير CSV (يوميّ)</a>
            {{-- G11: كشفُ الرواتب — صفٌّ لكلِّ موظّفٍ في النطاق بأيّامه وساعاته وشذوذاته --}}
            <a class="btn sm" @if ($xNight) title="{{ 'نقل الملفات ممنوع خارج وقت العمل — يعود متاحاً مع بداية الدوام' }}" @endif href="{{ route('reports.monthly.export', ['month'=>$month, 'mode'=>'payroll']) }}"
               title="صفٌّ لكلِّ موظّف — أيامُ العملِ والحضورِ والغيابِ والإجازةِ والساعاتُ والشذوذات">⬇️ كشف الرواتب CSV</a>
        @endif
    </div>
</div>

<article class="pe-sheet month">
    <header><div class="day"><b>{{ \App\Support\Platform\Modules\Face::month($m) }}</b><span>{{ $m->year }}<br>{{ number_format(count($rows)) }} موظفاً</span></div>
        <dl><div><dd>{{ $sum('came', number_format($agg['present'])) }}</dd><dt class="k1">يوم حضور</dt></div>
            <div><dd>{{ $sum('leave', number_format($agg['leave'])) }}</dd><dt class="k2">يوم إجازة</dt></div>
            {{-- الغياب = المختوم + المشتقُّ بالفرق (F10) — لا «صفر غياب» فوق شهرٍ بلا أختام --}}
            <div><dd>{{ $sum('away', number_format($agg['absent'] + $agg['unexcused'])) }}</dd><dt class="k3">يوم غياب</dt></div>
            @if (! $mask->hides('verdict') && $agg['absence_report']>0)<div><dd>{{ number_format($agg['absence_report']) }}</dd><dt>غياب لعدم التقرير</dt></div>@endif
            @if (! $mask->hides('out') && $agg['missing_out']>0)<div><dd>{{ number_format($agg['missing_out']) }}</dd><dt>انصراف مفقود (شذوذ)</dt></div>@endif
            @if (! $mask->hides('span') && $agg['invalid_span']>0)<div><dd>{{ number_format($agg['invalid_span']) }}</dd><dt>مدة غير صالحة (شذوذ)</dt></div>@endif
            <div><dd>{{ $sum('hours', number_format($agg['hours'],1)) }}</dd><dt>ساعة</dt></div></dl></header>
    <div class="tblwrap"><table class="tbl">
        <thead><tr>
            <th>الموظف</th><th>حضور</th><th>متأخر</th><th>ميداني/عن بعد</th><th>إجازة</th>
            <th>غياب</th><th>بلا تقرير</th><th>غياب لعدم التقرير</th><th>شذوذات</th><th>ساعات</th><th>أيام مقدَّم</th><th></th>
        </tr></thead>
        <tbody>
        @forelse ($rows as $eid => $r)
            @php $t = $r['totals']; $e = $r['employee']; @endphp
            <tr>
                <td><b>{{ FieldMask::title('hr', $e) }}</b>@if ($e->dept)<div class="sub">{{ $e->dept }}</div>@endif
                    @if (! in_array(null, [$t['present'], $t['leave'], $t['absent'], $t['unexcused'] ?? 0], true))
                    <div class="split" style="--m:{{ $m->daysInMonth }}" aria-hidden="true"><i class="ok" style="--w:{{ round($t['present'] / $m->daysInMonth * 100, 1) }}%"></i><i class="lv" style="--w:{{ round($t['leave'] / $m->daysInMonth * 100, 1) }}%"></i><i class="bad" style="--w:{{ round(($t['absent'] + ($t['unexcused'] ?? 0)) / $m->daysInMonth * 100, 1) }}%"></i></div>
                    @endif</td>
                <td class="mono">{{ $cell($t['present']) }}</td>
                <td class="mono">{{ $cell($t['late']) }}</td>
                <td class="mono">{{ $cell($t['field']) }}</td>
                <td class="mono">{{ $cell($t['leave']) }}</td>
                @php $abs = $t['absent'] + ($t['unexcused'] ?? 0); @endphp
                <td class="mono">@if ($t['absent'] === null) محجوب @elseif($abs)<span class="bdg bad" title="مختوم {{ $t['absent'] }} + بالفرق {{ $t['unexcused'] ?? 0 }}">{{ $abs }}</span>@else — @endif</td>
                <td class="mono">{{ $cell($t['missing']) }}</td>
                <td class="mono">@if ($t['absence_report'] === null) محجوب @elseif($t['absence_report'])<span class="bdg bad">{{ $t['absence_report'] }}</span>@else — @endif</td>
                <td class="mono">
                    @if (in_array(null, [$t['missing_out'], $t['invalid_span']], true)) محجوب @else
                    @if($t['missing_out'] ?? 0)<span class="bdg wn" title="دخولٌ بلا انصراف — الساعاتُ لا تُحتسب حتى يُصحَّح">انصراف مفقود ×{{ $t['missing_out'] }}</span>@endif
                    @if($t['invalid_span'] ?? 0)<span class="bdg bad" title="الانصرافُ قبلَ الدخول — صفٌّ يحتاج تصحيحاً">مدة غير صالحة ×{{ $t['invalid_span'] }}</span>@endif
                    @if(! ($t['missing_out'] ?? 0) && ! ($t['invalid_span'] ?? 0)) — @endif @endif</td>
                <td class="mono">{{ $cell($t['attendance_hours'], number_format((float) $t['attendance_hours'],1)) }}</td>
                <td class="mono">{{ $cell($t['reported']) }}</td>
                <td style="white-space:nowrap">
                    <a class="btn ghost xs" href="{{ route('reports.monthly.employee', ['emp'=>$e->id,'month'=>$month]) }}">سجل ↗</a>
                    <a class="btn ghost xs" href="{{ route('reports.monthly.export', ['month'=>$month,'emp'=>$e->id]) }}" title="{{ $xNight ? 'نقل الملفات ممنوع خارج وقت العمل — يعود متاحاً مع بداية الدوام' : 'تصدير هذا الموظف' }}">{{ $xNight ? '🌙' : '⬇️' }}</a>
                </td>
            </tr>
        @empty
            <tr><td colspan="12" class="sub">لا موظفين في نطاقك لهذا الشهر.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    <footer>العطلُ والمستقبلُ لا يُحتسبان غياباً؛ الغيابُ ليومِ عملٍ ماضٍ بلا ختمٍ وبلا إجازة.
        «الحالة المحتسَبة» في التصدير تعكس ما اعتمده المدير/الموارد البشرية (§41). للاعتماد والتوقيع:
        <a href="{{ route('reports.index', ['date'=>$month.'-01']) }}">مركز التقارير اليومية ↗</a></footer>
</article>
@endsection
