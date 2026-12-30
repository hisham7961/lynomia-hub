@extends('layouts.app')
@section('title', 'مركز التقارير اليومية')
@section('content')
@php
    // النغمةُ من الكاتبِ (N-29) — كانت ذراعُ `default` هنا تخالف «فريقي اليوم»
    $d = \Illuminate\Support\Carbon::parse($date);
@endphp
<div class="hero">
    <div><h2>📊 مركز التقارير اليومية</h2>
        <div class="sub">من حضر، ومن كتب، ومن حضر ولم يكتب.</div></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn ghost sm" href="{{ route('reports.review') }}">📥 تقارير للمراجعة</a>
        @if (\App\Support\Ai\Reports\DigestAccess::canUse(auth()->user()))<a class="btn ghost sm" href="{{ route('reports.projects') }}">📁 تقارير حسب المشروع</a>@endif
        @if (hub_can(auth()->user(), 'attend', 'v') || hub_can(auth()->user(), 'hr', 'v'))
            <a class="btn ghost sm" href="{{ route('reports.monthly', ['month' => \Illuminate\Support\Str::substr($date, 0, 7)]) }}">🗓️ الحضور الشهري</a>
        @endif
        <a class="btn ghost sm" href="{{ route('workforce.team') }}">🕗 فريقي اليوم</a>
    </div>
</div>



<article class="pe-sheet">
    <header><div class="day"><b>{{ $d->day }}</b><span>{{ \App\Support\Platform\Modules\Face::weekday($d) }}<br>{{ \App\Support\Platform\Modules\Face::month($d) }} {{ $d->year }}</span></div>
        @php $exp = max(1, (int) $summary['expected']); @endphp
        <div class="tally">
            <p><b>{{ number_format($summary['reported']) }}</b> قدّم تقريراً، من {{ number_format($summary['expected']) }} متوقَّعٌ منه تقرير</p>
            <div class="split" aria-hidden="true"><i class="ok" style="--w:{{ round($summary['reported'] / $exp * 100, 1) }}%"></i><i class="wn" style="--w:{{ round($summary['pending'] / $exp * 100, 1) }}%"></i><i class="bad" style="--w:{{ round($summary['missing'] / $exp * 100, 1) }}%"></i></div>
            <ul><li class="wn"><b>{{ number_format($summary['pending']) }}</b> بانتظار التقرير</li><li class="bad"><b>{{ number_format($summary['missing']) }}</b> حاضرٌ بلا تقرير</li>
                @if ($summary['absence'] > 0)<li class="bad"><b>{{ number_format($summary['absence']) }}</b> غياب لعدم التقرير</li>@endif
                @if ($summary['late'] > 0)<li class="wn"><b>{{ number_format($summary['late']) }}</b> تقريرٌ متأخّر</li>@endif
                @if ($summary['pending_review'] > 0)<li><b>{{ number_format($summary['pending_review']) }}</b> بند بانتظار المراجعة</li>@endif</ul>
        </div></header>
    <form method="get" class="pe-ask">
    <label>اليوم<br><span><a class="btn ghost xs" href="{{ route('reports.index', ['date' => $d->copy()->subDay()->toDateString(), 'compliance' => $filter]) }}">‹ أمس</a>
        <input type="date" name="date" value="{{ $date }}" data-submit-on-change>
        <a class="btn ghost xs" href="{{ route('reports.index', ['date' => $d->copy()->addDay()->toDateString(), 'compliance' => $filter]) }}">غد ›</a></span></label>
    <label>الموظف<br><input type="text" name="q" value="{{ $q }}" placeholder="اسم" class="in"></label>
    <label>الحالة<br>
        <select name="compliance" class="in" data-submit-on-change>
            <option value="">الكل</option>
            <option value="reported" @selected($filter==='reported')>قدّم تقريراً</option>
            <option value="missing" @selected($filter==='missing')>حاضرٌ بلا تقرير (بعد المهلة)</option>
            <option value="pending" @selected($filter==='pending')>بانتظار التقرير</option>
            <option value="absence" @selected($filter==='absence')>غياب لعدم التقرير</option>
            <option value="present" @selected($filter==='present')>حاضر فعليّاً</option>
        </select></label>
    <button class="btn sm">تصفية</button>
</form>
    <div class="tblwrap"><table class="tbl">
        <thead><tr>
            <th>الموظف</th><th>الحضور الفعليّ</th><th>الوقت</th><th>التقرير</th>
            <th>المشاريع</th><th>ساعات</th><th>المراجعة</th><th>الحالة المحتسَبة</th><th></th>
        </tr></thead>
        <tbody>
        @forelse ($rows as $c)
            @php $emp = $c['employee']; @endphp
            <tr>
                <td><b>{{ $emp->name }}</b>@if ($emp->dept)<div class="sub">{{ $emp->dept }}</div>@endif</td>
                <td>@if ($c['physical'])<span class="bdg {{ $c['tones']['physical'] }}">{{ $c['physical'] }}</span>
                    {{-- ورديّةٌ عبرت منتصفَ الليل وما تزال مفتوحة — لا «لم يسجّل» (N-19) --}}
                    @elseif (! empty($c['open_shift']))
                        <span class="bdg ok" title="ورديّةٌ بدأت أمس وما تزال مفتوحة">🌙 على رأس العمل منذ {{ substr($c['open_shift']['time_in'], 0, 5) }} (أمس)</span>
                    @else<span class="bdg wn">لم يسجّل</span>@endif</td>
                <td class="mono sub">{{ $c['time_in'] ?: '—' }}@if($c['time_out']) – {{ $c['time_out'] }}@endif
                    {{-- F11: دخولٌ بلا انصرافٍ في يومٍ ماضٍ — لا سقوطَ صامتاً، ورابطُ تصحيحِ HR --}}
                    @if ($c['checked_in'] && ! $c['checked_out'] && $date < \App\Support\Platform\BusinessDate::today())
                        @if ($c['attendance'] && hub_can(auth()->user(), 'attend', 'e'))
                            <a class="bdg wn" href="{{ route('m.edit', ['attend', $c['attendance']->id]) }}" title="صحّح صفَّ الحضور — الساعاتُ لا تُختلق">انصراف مفقود ✎</a>
                        @else
                            <span class="bdg wn" title="دخولٌ بلا انصراف — الساعاتُ لا تُحتسب حتى يُصحَّح">انصراف مفقود</span>
                        @endif
                    @endif</td>
                <td><span class="bdg {{ $c['tones']['compliance'] }}">{{ $c['labels']['compliance'] }}</span>
                    @if ($c['late'])<span class="bdg wn">متأخّر</span>@endif</td>
                <td class="sub">{{ \Illuminate\Support\Str::limit(collect($c['projects'])->map(fn($p)=>$projLabels[$p]??'—')->implode(' · '), 32) ?: ($c['has_non_project'] ? 'عمل داخليّ' : '—') }}</td>
                <td class="mono">{{ $c['reported_hours'] ? number_format($c['reported_hours'],1) : '—' }}</td>
                <td>@if ($c['review']['needs_revision'])<span class="bdg wn">تنقيح</span>
                    @elseif ($c['review']['pending'])<span class="bdg">بانتظار</span>
                    @elseif ($c['review']['accepted'])<span class="bdg ok">مقبول</span>@else —@endif</td>
                <td>@if ($c['verdict_pending'] ?? false)<span class="bdg" title="لم يبدأ الدوامُ بعد — لا يُعلَن حكمٌ قبل موعده">—</span>@else<span class="bdg {{ $c['tones']['effective'] }}" title="{{ $c['reason'] }}">{{ $c['labels']['effective'] }}</span>@endif</td>
                <td>@if ($emp->user_id)<a class="btn ghost xs" href="{{ route('reports.day', ['emp' => $emp->id, 'date' => $date]) }}">تفصيل ↗</a>@endif</td>
            </tr>
        @empty
            <tr><td colspan="9" class="sub">لا موظفين مطابقين في نطاقك لهذا اليوم.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    <footer>«حضورٌ بلا تقرير» بعد المهلة يُحتسب غيابًا لعدم تقديم التقرير حسب السياسة، والحضورُ الفيزيائيّ لا يُطمَس.</footer>
</article>
@endsection
