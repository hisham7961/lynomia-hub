@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'سجل الحضور — ' . FieldMask::title('hr', $employee))
@section('content')
@php
    $m = \Illuminate\Support\Carbon::parse($month . '-01');
    $prev = $m->copy()->subMonth()->format('Y-m');
    $next = $m->copy()->addMonth()->format('Y-m');
    $wd = ['Sat'=>'السبت','Sun'=>'الأحد','Mon'=>'الاثنين','Tue'=>'الثلاثاء','Wed'=>'الأربعاء','Thu'=>'الخميس','Fri'=>'الجمعة'];
@endphp
<div class="hero">
    <div>
        <h2>🗓️ {{ FieldMask::title('hr', $employee) }} <span class="sub mono">{{ $month }}</span></h2>
        <div class="sub">بطاقةُ الدوام يوماً بيوم.</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <a class="btn ghost sm" href="{{ route('reports.monthly', ['month'=>$month]) }}">‹ الحضور الشهري</a>
        <a class="btn ghost sm" href="{{ route('reports.monthly.employee', ['emp'=>$employee->id,'month'=>$prev]) }}">‹ {{ $prev }}</a>
        <a class="btn ghost sm" href="{{ route('reports.monthly.employee', ['emp'=>$employee->id,'month'=>$next]) }}">{{ $next }} ›</a>
        @php $xNight = hub_export_blocked_now(['attend', 'hr']); @endphp
        <a class="btn sm" href="{{ route('reports.monthly.export', ['month'=>$month,'emp'=>$employee->id]) }}"
           @if ($xNight) title="{{ 'نقل الملفات ممنوع خارج وقت العمل — يعود متاحاً مع بداية الدوام' }}" @endif>@if ($xNight)🌙@endif ⬇️ تصدير CSV</a>
    </div>
</div>

@php $hm = fn ($t) => preg_match('/^(\d{1,2}):(\d{2})/', (string) $t, $mm) ? $mm[1] * 60 + $mm[2] : null; @endphp
<article class="pe-sheet punch">
    <header><div class="day"><b>{{ \App\Support\Platform\Modules\Face::month($m) }}</b><span>{{ $m->year }}<br>{{ FieldMask::title('hr', $employee) }}</span></div><dl>
    <div><dd>{{ $totals['present'] ?? 'محجوب' }}</dd><dt>يوم حضور</dt></div>
    <div><dd>{{ $totals['leave'] ?? 'محجوب' }}</dd><dt>إجازة</dt></div>
    {{-- الغياب = المختوم + المشتقُّ بالفرق (يومُ عملٍ ماضٍ بلا ختمٍ وبلا إجازة · F10) --}}
    <div><dd>{{ $totals['absent'] === null ? 'محجوب' : $totals['absent'] + ($totals['unexcused'] ?? 0) }}</dd><dt>غياب</dt></div>
    @if ($totals['absence_report']>0)<div><dd>{{ $totals['absence_report'] }}</dd><dt>غياب لعدم التقرير</dt></div>@endif
    @if (($totals['missing_out'] ?? 0) > 0)
        <div><dd>{{ $totals['missing_out'] }}</dd><dt>انصراف مفقود (شذوذ)</dt></div>
    @endif
    @if (($totals['invalid_span'] ?? 0) > 0)
        <div><dd>{{ $totals['invalid_span'] }}</dd><dt>مدة غير صالحة (شذوذ)</dt></div>
    @endif
    <div><dd>{{ $totals['attendance_hours'] === null ? 'محجوب' : number_format($totals['attendance_hours'],1) }}</dd><dt>ساعة</dt></div>
    <div><dd>{{ $totals['reported'] ?? 'محجوب' }}</dd><dt>يوم مقدَّم</dt></div>
</dl></header>

    <div class="tblwrap"><table class="tbl">
        <thead><tr><th>اليوم</th><th></th><th>حضور</th><th>انصراف</th><th class="tl">اليوم على ساعاته</th><th>ساعات</th><th>الحالة الفعلية</th><th>التقرير</th><th>الحالة المحتسَبة</th></tr></thead>
        <tbody>
        @foreach ($days as $d)
            @php $day = \Illuminate\Support\Carbon::parse($d['date']); $dow = $wd[$day->format('D')] ?? ''; @endphp
            <tr @class(['idle' => in_array($d['kind'], ['off', 'future', 'holiday'], true)])>
                <td class="mono">{{ $d['date'] }}</td>
                <td class="sub">{{ $dow }}</td>
                @php $hid = $d['hid']; @endphp
                <td class="mono">{{ isset($hid['in']) ? 'محجوب' : ($d['time_in'] ?: '—') }}</td>
                <td class="mono">{{ isset($hid['out']) ? 'محجوب' : ($d['time_out'] ?: '—') }}
                    {{-- F11: دخولٌ بلا انصرافٍ في يومٍ ماضٍ — شارةٌ صريحة، ورابطُ تصحيحِ HR القائم --}}
                    @if ($d['missing_out'] ?? false)
                        @if (($d['att_id'] ?? null) && hub_can(auth()->user(), 'attend', 'e'))
                            <a class="bdg wn" href="{{ route('m.edit', ['attend', $d['att_id']]) }}" title="صحّح صفَّ الحضور — الساعاتُ لا تُختلق">انصراف مفقود ✎</a>
                        @else
                            <span class="bdg wn" title="دخولٌ بلا انصراف — الساعاتُ لا تُحتسب حتى يُصحَّح">انصراف مفقود</span>
                        @endif
                    @endif
                    {{-- G10: صفٌّ مستحيلٌ سابقٌ للحارس (الانصرافُ قبلَ الدخول) — يُفضَح لا يُعرَض «حاضراً» نظيفاً --}}
                    @if ($d['invalid_span'] ?? false)
                        @if (($d['att_id'] ?? null) && hub_can(auth()->user(), 'attend', 'e'))
                            <a class="bdg bad" href="{{ route('m.edit', ['attend', $d['att_id']]) }}" title="الانصرافُ قبلَ الدخول — صحّح الوقتَين">مدة غير صالحة ✎</a>
                        @else
                            <span class="bdg bad" title="الانصرافُ قبلَ الدخول — لا ساعاتٍ تُحتسب">مدة غير صالحة</span>
                        @endif
                    @endif</td>
                @php $pi = $hm($d['time_in']); $po = $hm($d['time_out']); @endphp
                <td class="tl"><span class="spanbar">@if ($pi !== null && ! isset($hid['out']))<i class="{{ $po === null || $po <= $pi ? 'open' : '' }}" style="left:{{ round($pi / 14.4, 2) }}%;width:{{ $po !== null && $po > $pi ? round(($po - $pi) / 14.4, 2) : 1.5 }}%"></i>@endif</span></td>
                <td class="mono">{{ isset($hid['hours']) ? 'محجوب' : ($d['hours'] ? number_format($d['hours'],1) : '—') }}</td>
                <td>@if(in_array($d['kind'], ['off', 'future'], true))—@else<span class="bdg {{ $d['tone'] }}">{{ $d['label'] }}</span>@if($d['late'] ?? false)<span class="bdg wn">متأخر</span>@endif @endif</td>
                <td>{{ $d['report'] ?: '—' }}</td>
                <td>@if (isset($hid['verdict'])){{ $d['effective'] }}@elseif($d['effective_key'] ?? null)<span class="bdg {{ $d['effective_key']==='present'?'ok':($d['effective_key']==='absent_due_to_missing_report'?'bad':'') }}">{{ $d['effective'] }}</span>@else —@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    <footer>المستقبلُ «—» (لم يقع)، وعطلةُ الأسبوع «عطلة»، والإجازةُ المعتمدة «إجازة» —
        و«غائب» ليومِ عملٍ ماضٍ بلا ختمٍ وبلا إجازة (مختوماً كان أو محسوباً بالفرق).
        «انصراف مفقود» شذوذٌ ظاهرٌ: الساعاتُ لا تُختلق حتى يُصحَّح الصفُّ من الموارد البشرية —
        ومتى صُحِّح الانصرافُ احتُسبت ساعاتُه تلقائياً (الفرقُ بين الوقتَين)، و«مدة غير صالحة» صفٌّ
        انصرافُه قبلَ دخولِه يحتاج تصحيحاً.</footer>
</article>
@endsection
