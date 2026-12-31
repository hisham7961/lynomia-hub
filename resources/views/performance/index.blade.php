@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'لوحة الأداء — OKRs وKPIs')
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>الأدوات</span><span aria-hidden="true">‹</span><b>لوحة الأداء</b></nav>
        <h2>📈 لوحة الأداء</h2>
        <div class="sub">مؤشرات الشركة المحسوبة · الأهداف (OKR) · أداء الموظفين آخر ٣٠ يوماً</div>
    </div>
    @if (hub_can(auth()->user(), 'okrs', 'a'))
        <a class="btn p sm" href="{{ route('m.create', 'okrs') }}">＋ هدف جديد</a>
    @endif
</div>

{{-- مؤشرات الشركة --}}
@php $coH = $company['hid']; @endphp
@if ($company['converted'])@include('partials._convertedcur', ['currency' => $currency, 'what' => 'الإيرادُ والنموُّ والهامش أدناه'])@endif
<dl class="pe-marks">
    <div class="top1"><dd>@if ($coH['money']) محجوب @elseif ($company['rev'] === null) {{ $company['revBy'] }} @else{{ number_format($company['rev'], 0) }} <small>{{ $currency }}</small>@endif</dd><dt>إيراد الشهر</dt>
        <p class="{{ ($company['growth'] ?? 0) < 0 ? 'down' : '' }}">{{ $coH['money'] ? 'محجوب عن دورك، ومعه' : ($company['rev'] === null ? 'عملاتٌ بلا سعر صرف، فلا يُحسب' : '') }} {{ $company['growth'] !== null ? ($company['growth'] >= 0 ? '▲ +' : '▼ ') . $company['growth'] . '٪' : ($coH['money'] || $company['rev'] === null ? '' : '—') }} نمو الإيراد عن الأيام نفسها من الشهر الماضي</p></div>
    <div class="{{ ($company['margin'] ?? 0) < 0 ? 'bad' : '' }}"><dd>{{ $coH['money'] ? 'محجوب' : ($company['margin'] !== null ? $company['margin'] . '٪' : '—') }}</dd><dt>هامش الربحية</dt></div>
    <div><dd>{{ $coH['projects'] ? 'محجوب' : ($company['projPct'] !== null ? $company['projPct'] . '٪' : '—') }}</dd><dt>إكمال المشاريع{{ $coH['projects'] ? '' : ' (' . $company['projDone'] . '/' . $company['projTotal'] . ')' }}</dt></div>
    <div><dd>{{ $company['newClients'] }}</dd><dt>عملاء جدد هذا الشهر</dt></div>
    <div><dd>{{ $company['activeP'] ?? 'محجوب' }}</dd><dt>جهات نشطة (حركة ٩٠ يوماً)</dt></div>
    <div class="{{ $company['crit'] ? 'bad' : '' }}"><dd>{{ $company['crit'] ?? 'محجوب' }}</dd><dt>أعطال حرجة مفتوحة</dt></div>
</dl>

{{-- الأهداف — النسبةُ **محسوبةٌ من نتائجها** (OkrCentre ⟵ hub_okr_progress) لا
     مقروءةٌ من عمود `objectives.progress` المخزَّن: كانت هذه الشاشة تقرأ العمود
     و/okrs تحسب، فيختلف رقمُ الهدف الواحد بين شاشتين وأحدُهما كاذبٌ حتماً. --}}
<section class="pe-goals">
    <header><h3>الأهداف والنتائج</h3>
        <p>{{ $okrs['n'] }} هدفاً{{ $okrs['measured'] === null ? '، ونسبُها محجوبة عن دورك' : '، ' . $okrs['measured'] . ' مقيساً' }}
        @if ($okrs['overdue'] !== null)<span class="{{ $okrs['overdue'] ? 'bad' : '' }}">{{ $okrs['overdue'] }} فات موعدَه</span>@endif
        @if ($okrs['blocked'] !== null)<span class="{{ $okrs['blocked'] ? 'bad' : '' }}">{{ $okrs['blocked'] }} متعثّر</span>@endif
        @if ($okrs['stalled'] !== null)<span>{{ $okrs['stalled'] }} راكد</span>@endif</p>
        @if (hub_can(auth()->user(), 'okrs', 'v'))<a class="btn ghost sm" href="{{ route('okrs.board') }}">مركز الأهداف ←</a>@endif</header>
    @forelse ($okrs['levels'] as $level => $items)
        <div class="lvl"><h4>{{ $level === 'الشركة' ? '🏢' : ($level === 'قسم' ? '🗂️' : ($level === 'مشروع' ? '🚀' : '👤')) }} {{ $level }}</h4>
        <div>@foreach ($items as $row)
            @php $o = $row['o']; @endphp
            <article style="--v:{{ min(100, max(0, (int) ($row['pct'] ?? 0))) }}%" class="{{ $row['pct'] === null ? 'nil' : '' }}"><b>{{ $okrs['hid']['pct'] ? 'محجوب' : ($row['pct'] === null ? '—' : $row['pct'] . '٪') }}</b>
                <div><a href="{{ route('m.show', ['okrs', $o->id]) }}">{{ FieldMask::title('okrs', $o) }}</a>
                    <small>{{ implode('، ', array_filter([$o->period, $row['owner'], $row['project'], $o->due ? 'حتى ' . substr((string) $o->due, 0, 10) : null])) }}</small></div>
                @if ($o->status)<span class="bdg {{ hub_tone($o->status) }}">{{ $o->status }}</span>@endif</article>
        @endforeach</div></div>
    @empty
        <p class="sub">لا أهداف مفتوحة — أنشئ هدفاً بمستواه (شركة/قسم/مشروع/موظف) ونتائجَ رئيسية تُقاس منها نسبتُه</p>
    @endforelse
</section>

{{-- أداء الموظفين --}}
{{-- اللافتةُ تقول المدى المقروءَ لا نصّاً محفوظاً (W-2) --}}
<section class="pe-form">
    <h3>أداء الموظفين — {{ $range->label() }}</h3>
    <div>
    @forelse ($people as $p)
        <article>
            <header><i aria-hidden="true">{{ mb_substr(preg_replace('/[^\p{L}]+/u', '', $p->name) ?: '؟', 0, 1) }}</i>
                <h4>@if ($p->empId)<a href="{{ route('portal.employee', $p->empId) }}">{{ $p->name }}</a>@else{{ $p->name }}@endif</h4>
                @if ($p->rating)<span class="bdg {{ hub_tone($p->rating) }}" title="تقييم المدير">{{ $p->rating }}</span>@endif</header>
            @php $pH = fn ($v, $of) => $v ?? (($p->hid[$of] ?? false) ? 'محجوب' : 0); @endphp
            <div class="arc {{ $p->onTimePct === null ? 'nil' : ($p->onTimePct >= 80 ? 'ok' : ($p->onTimePct >= 50 ? 'wn' : 'bad')) }}" style="--v:{{ $p->onTimePct ?? 0 }}"><b>{{ $p->onTimePct !== null ? $p->onTimePct . '٪' : (($p->hid['due'] ?? false) ? 'محجوب' : '—') }}</b><span>الالتزام بالمواعيد</span></div>
            <dl><div><dd><b>{{ $pH($p->done, 'tasks') }}</b></dd><dt>مهام أُنجزت</dt></div><div class="{{ $p->lateNow ? 'bad' : '' }}"><dd>{{ $pH($p->lateNow, 'due') }}</dd><dt>متأخرة الآن</dt></div>
                <div><dd>{{ $pH($p->tix, 'tickets') }}</dd><dt>تذاكر حُلّت</dt></div><div><dd>{{ $p->avgRes !== null ? $p->avgRes . ' س' : (($p->hid['tickets'] ?? false) ? 'محجوب' : '—') }}</dd><dt>متوسط الحل</dt></div></dl>
        </article>
    @empty
        <p class="sub">{{ $peopleHid ? 'أرقامُ المهام والتذاكر محجوبة عن دورك.' : 'لا نشاط مسجل بعد — الأرقام تتجمع تلقائياً مع عمل الفريق' }}</p>
    @endforelse
    </div>
</section>
{{-- (WP-7.3) الأرقام من قارئ التنفيذ الواحد ExecutionStats: «أُنجز» من ختم الإنجاز لا من آخر تعديل --}}
<details class="pe-how"><summary>كيف تُحسب هذه الأرقام؟</summary><p>الالتزام = المنجزة قبل موعدها من ذات المواعيد · «أُنجز» من ختم الإنجاز على المهمة، فتعديلٌ لاحقٌ لا يغيّر تاريخَها ولا يقلب النسبة · متوسط الحل من ختم حلّ التذكرة أو آخر تعديلها · تقييم المدير من حقل «التقييم» في ملف الموظف ويخضع لصلاحية الحقل</p></details>
@endsection
