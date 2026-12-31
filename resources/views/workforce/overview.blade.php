@extends('layouts.app')
@section('title', 'نظرة القوى العاملة')
@section('content')
{{-- WP-7.2 · spec §46: ما أُنجز، ما تأخّر، الالتزام، اختلال التوزيع — أرقامُ تنفيذٍ
     لا مراقبةٌ شخصية: لا زيارات صفحات، ولا ترتيبَ موظفين بالنشاط، ولا درجاتٍ أمنية. --}}
@php
    /* (§49 · §25 — لا طريقَ مسدود) هذه الشاشةُ تُقرأ لحاملِ راية المراقبة، وأرقامُها
       أرقامُ منشأةٍ يحقّ له. أمّا **الوجهات** فلكلٍّ حارسُها: `activity.index` للمالك
       وحدَه، و`support` بـ`tickets:v`، و`workforce.team` بـ`hr:v`، وصفحاتُ الوحدات
       بمصفوفة القارئ. فالرقمُ يبقى ويسقط الرابطُ وحدَه لمن لا يفتحه — لا رقمَ
       يُحجب (ذلك كذبٌ)، ولا رابطٌ يَعِد ببابٍ يردّه ٤٠٣. */
    $wfU = auth()->user();
    $wfMod = fn (string $m, ...$args) => hub_can($wfU, $m, 'v') ? route(...$args) : null;
@endphp
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>الفريق</span><span aria-hidden="true">‹</span><b>نظرة القوى العاملة</b></nav>
        <h2>🧭 نظرة القوى العاملة</h2>
        <div class="sub">ما أُنجز وما تأخّر وأين اختلالُ التوزيع — أرقامُ تنفيذٍ لا مراقبةٌ شخصية</div>
    </div>
    <div class="crow" style="margin-top:0">
        <a class="btn ghost sm" href="{{ route('capacity') }}">📊 القدرات والاستغلال</a>
        @if (hub_can($wfU, 'hr', 'v'))<a class="btn ghost sm" href="{{ route('workforce.team') }}">👥 فريقي اليوم</a>@endif
    </div>
</div>

@include('partials.timerange', ['range' => $range])

@php
    $wfCmp = $x['completed'];
    $wfOt = $x['on_time'];
    $wfSla = $x['sla_breaches'];
    $wfRisk = $x['projects_at_risk'];
    // المحجوبُ `null`: يُكتب «محجوب» بلا لونٍ يحكم عليه
    $wfN = fn ($v) => $v ?? 'محجوب';
    $wfT = fn ($v, $hot) => $v === null ? '' : ($v ? $hot : 'ok');
@endphp
{{-- الإنجازُ واتجاهُه في لوحٍ واحد، وما يعيقه بجانبه قائمةَ مصابيح --}}
<div class="pe-run">
    <section class="did"><header><b>{{ $wfCmp ? (int) $wfCmp['cur'] : 'محجوب' }}</b><div><h3>أُنجز في النافذة</h3>
            <p title="من ختم الإنجاز completed_at — تعديلٌ لاحقٌ على مهمةٍ منجزة لا يغيّر الرقم">@if (! $wfCmp) محجوب عن دورك @elseif ($wfCmp['pct'] === null) النافذة السابقة: {{ (int) ($wfCmp['prev'] ?? 0) }}
                @else @include('partials.change', ['dir' => $wfCmp['pct'], 'pct' => ($wfCmp['pct'] > 0 ? '+' : '') . $wfCmp['pct'], 'good' => 'up']) عن النافذة السابقة ({{ (int) $wfCmp['prev'] }}) @endif</p></div>
            @if ($wfMod('tasks', 'm.index', 'tasks'))<a class="btn ghost sm" href="{{ $wfMod('tasks', 'm.index', 'tasks') }}">المهام ←</a>@endif</header>
        @include('partials.cc.trend', ['series' => $x['trend'] ?? [], 'unit' => 'مهمة',
            'empty' => $wfCmp ? 'لا مهامَّ أُنجزت في هذه النافذة' : 'حالةُ المهام محجوبة عن دورك'])
        <small>مهامٌ أُنجزت لكل يوم؛ والنافذةُ الأطول من ٤٠ يوماً تُجمع حزماً متساوية</small></section>
    <ul class="lamps">
    @foreach ([
        ['متأخّرة الآن', $wfN($x['overdue']), $wfT($x['overdue'], 'bad'), 'مهامٌ مفتوحةٌ فات موعدُها', $wfMod('tasks', 'm.index', 'tasks')],
        ['الالتزام بالموعد', ! $wfOt ? 'محجوب' : ($wfOt['pct'] === null ? '—' : $wfOt['pct'] . '٪'), ($wfOt['pct'] ?? null) === null ? '' : ($wfOt['pct'] >= 80 ? 'ok' : ($wfOt['pct'] >= 50 ? 'wn' : 'bad')),
            ! $wfOt ? null : ($wfOt['with_due'] ? $wfOt['on_time'] . ' في الموعد من ' . $wfOt['with_due'] . ' منجزةٍ لها موعد' : 'لا منجزاتٍ لها موعدٌ في النافذة'), null],
        ['خرق SLA في النافذة', $wfN($wfSla['n'] ?? null), $wfT($wfSla['n'] ?? null, 'bad'), ! $wfSla ? null : 'من ' . $wfSla['of'] . ' تذكرة في النافذة' . ($wfSla['capped'] ? ' (عيّنة بسقف ' . \App\Support\Workforce\ExecutionStats::SLA_SAMPLE_CAP . ')' : ''), $wfMod('tickets', 'support')],
        ['مشاريع في خطر', $wfN($wfRisk['n'] ?? null), $wfT($wfRisk['n'] ?? null, 'bad'), ! $wfRisk ? null : 'صحةٌ دون ٥٥ من ' . $wfRisk['of'] . ' مشروعٍ مفتوح' . ($wfRisk['capped'] ? ' (بسقف ' . \App\Support\Workforce\ExecutionStats::HEALTH_SAMPLE_CAP . ')' : ''), $wfMod('projects', 'm.index', 'projects')],
        ['اعتمادات معلّقة', $wfN($x['pending_approvals']), $wfT($x['pending_approvals'], 'wn'), null, $wfMod('approvals', 'm.index', 'approvals')],
        ['تذاكر مفتوحة', $wfN($x['open_tickets']), '', null, $wfMod('tickets', 'support')],
        ['نشطون اليوم', $x['active_today'], '', 'لهم نبضةُ جلسةٍ منذ منتصف الليل', hub_is_owner() ? route('activity.index') : null],
    ] as [$lL, $lV, $lT, $lS, $lU])
        <li class="{{ $lT }}"><b>{{ $lV }}</b><span>@if ($lU)<a href="{{ $lU }}">{{ $lL }}</a>@else{{ $lL }}@endif @if ($lS)<small>{{ $lS }}</small>@endif</span></li>
    @endforeach
    </ul>
</div>

@php $wfMax = max(1, ...collect($x['departments'] ?? [])->flatMap(fn ($d) => [$d['open'], $d['overdue'], $d['done']])->push(1)->all()); @endphp
<section class="pe-depts">
    <h3>الأقسام <small>القسمُ من ملفّ الموظف</small></h3>
    <div class="tblwrap">
    <table class="tbl">
        <thead><tr>
            @include('partials.cc.th', ['col' => 'dept', 'label' => 'القسم', 'default' => 'open'])
            @include('partials.cc.th', ['col' => 'heads', 'label' => 'موظفون', 'default' => 'open'])
            @include('partials.cc.th', ['col' => 'open', 'label' => 'مهام مفتوحة', 'default' => 'open'])
            @include('partials.cc.th', ['col' => 'overdue', 'label' => 'متأخّرة', 'default' => 'open'])
            @include('partials.cc.th', ['col' => 'done', 'label' => 'أُنجز في النافذة', 'default' => 'open'])
            @include('partials.cc.th', ['col' => 'ontime', 'label' => 'الالتزام', 'default' => 'open'])
        </tr></thead>
        <tbody>
        @forelse ($x['departments'] ?? [] as $wfD)
            <tr>
                <td><b>{{ $wfD['dept'] !== '' ? $wfD['dept'] : 'بلا قسم' }}</b></td>
                <td class="sub">{{ $wfN($wfD['heads']) }}</td>
                @foreach (['open' => '', 'overdue' => ' late', 'done' => ' done'] as $wfK => $wfC)
                <td>@if ($wfD[$wfK] === null)<span class="sub">محجوب</span>@else<span class="bar{{ $wfC }}" style="--v:{{ round($wfD[$wfK] / $wfMax * 100) }}%"><i></i>{{ $wfD[$wfK] }}</span>@endif</td>
                @endforeach
                <td>@if ($wfD['on_time_pct'] === null)<span class="sub">{{ $wfD['overdue'] === null ? 'محجوب' : '—' }}</span>@else
                    <span class="bdg {{ $wfD['on_time_pct'] >= 80 ? 'ok' : ($wfD['on_time_pct'] >= 50 ? 'wn' : 'bad') }}">{{ $wfD['on_time_pct'] }}٪</span>@endif</td>
            </tr>
        @empty
            @include('partials.empty', ['colspan' => 6, 'icon' => '🏷️',
                'text' => $x['departments'] === null ? 'قسمُ الموظف محجوب عن دورك، فلا لوحَ بالأقسام.'
                    : 'لا مهامَّ مرتبطةً بموظفين لهم حساباتٌ مربوطة — اربط الحسابات من الملفات الوظيفية ليظهر اللوح'])
        @endforelse
        </tbody>
    </table>
    </div>
</section>

@php $wfL = $x['load']; @endphp
{{-- ميزان: الفارغُ في كفّة، والمثقلُ في كفّة، والميلُ من الأعداد نفسها --}}
@php
    $wfOver = $wfL['over'] ?? []; $wfHeavy = $wfL['heavy_overdue'] ?? []; $wfIdle = $wfL['idle'] ?? [];
    $wfBlind = $wfL['over'] === null || $wfL['heavy_overdue'] === null || $wfL['idle'] === null;
    $wfTilt = $wfBlind ? 0 : max(-7, min(7, (count($wfOver) + count($wfHeavy) - count($wfIdle)) * 2));
@endphp
<section class="pe-scale">
    <header><h3>ميزان الحمل</h3><p>{{ $wfL['from'] }} ← {{ $wfL['to'] }} @if ($wfL['spread'])<b>تشتّت التوزيع {{ $wfL['spread']['gap'] }}٪</b>@endif</p></header>
    <div class="arm" style="--t:{{ -$wfTilt }}deg" aria-hidden="true"><i></i></div>
    <div class="pans">
        <div class="idle"><h4><b>{{ $wfL['idle'] === null ? 'محجوب' : count($wfIdle) }}</b>بلا تكليفٍ مفتوح</h4><ul>@foreach (array_slice($wfIdle, 0, 5) as $wfI)<li>@if ($wfI['id'] && hub_can($wfU, 'hr', 'v'))<a href="{{ route('m.show', ['hr', $wfI['id']]) }}">{{ $wfI['name'] }}</a>@else{{ $wfI['name'] }}@endif</li>@endforeach</ul></div>
        <div class="late"><h4><b>{{ $wfL['heavy_overdue'] === null ? 'محجوب' : count($wfHeavy) }}</b>تأخّرٌ كثيف ({{ \App\Support\Workforce\ExecutionStats::HEAVY_OVERDUE_MIN }}+ مهامَّ فائتة)</h4><ul>@foreach (array_slice($wfHeavy, 0, 5) as $wfH)<li>{{ $wfH['name'] }} <b>{{ $wfH['n'] }}</b></li>@endforeach</ul></div>
        <div class="over"><h4><b>{{ $wfL['over'] === null ? 'محجوب' : count($wfOver) }}</b>فوق الطاقة</h4><ul>@foreach (array_slice($wfOver, 0, 5) as $wfO)<li>@if ($wfO['id'] && hub_can($wfU, 'hr', 'v'))<a href="{{ route('m.show', ['hr', $wfO['id']]) }}">{{ $wfO['name'] }}</a>@else{{ $wfO['name'] }}@endif <b>{{ $wfO['load'] }}٪</b></li>@endforeach</ul></div>
    </div>
    @if (! $wfBlind && ! count($wfOver) && ! count($wfHeavy) && ! count($wfIdle))<p class="sub">لا اختلالَ ظاهرٌ في التوزيع على هذه النافذة</p>@endif
    @if ($wfL['unlinked'])<p class="sub">⚠️ {{ $wfL['unlinked'] }} موظفاً بلا حساب مستخدمٍ مربوط — لا تُحتسب مهامُهم في الميزان. اربطهم من ملفاتهم الوظيفية.</p>@endif
</section>

{{-- ── Control Plane: Phase 7 (WP-7.4) — الاختناقات ── --}}
@php
    $bnW = $bn['waiting'];
    $bnS = $bn['stalled'];
    $bnR = $bn['reopened'];
    $bnSig = $bn['signals'];
    // ساعاتٌ للقراءة: دون يومين تُعرض ساعاتٍ، وفوقهما أياماً — و«—» حين لا قياس
    $bnH = fn ($h) => $h === null ? '—'
        : ($h >= 48 ? number_format($h / 24, 1) . ' يوماً' : number_format($h, 1) . ' ساعة');
    $bnSigN = count($bnSig['proj.stalled']) + count($bnSig['proj.blockers']) + count($bnSig['sla.breach']);
@endphp
{{-- الاختناقُ أبواباً: كلما كثر المنتظرون ضاق الباب، وعمرُ أقدمِهم تحته --}}
@php
    $bnG = [
        ['اعتمادات تنتظر الحسم', $bnW['approvals']['pending'] ?? null, ($bnW['approvals']['oldest_days'] ?? null) !== null ? 'أقدمُها منذ ' . $bnW['approvals']['oldest_days'] . ' يوماً' : null],
        ['تذاكر «بانتظار العميل»', $bnW['tickets_waiting']['n'] ?? null, ($bnW['tickets_waiting']['oldest_days'] ?? null) !== null ? 'أقدمُها بلا تحديث منذ ' . $bnW['tickets_waiting']['oldest_days'] . ' يوماً' : null],
        ['مهام «متوقفة»', $bnW['tasks_paused']['n'] ?? null, ($bnW['tasks_paused']['oldest_days'] ?? null) !== null ? 'أقدمُها بلا تحديث منذ ' . $bnW['tasks_paused']['oldest_days'] . ' يوماً' : null],
        ['مهام راكدة', $bnS['n'], 'مفتوحة بلا مساسٍ منذ ' . $bnS['threshold_days'] . '+ أيام'],
        ['مرات إعادة فتح تذاكر', $bnR['total'], $bnR['n'] === null ? null : 'على ' . $bnR['n'] . ' تذكرة' . ($bnR['capped'] ? ' — عيّنة بسقف ' . \App\Support\Workforce\ExecutionStats::REOPEN_SAMPLE_CAP : '')],
    ];
    $bnMax = max(1, ...array_column($bnG, 1));
@endphp
<section class="pe-throat">
    <header><h3>أين الاختناق؟</h3><p>متوسط انتظار الاعتماد @if (! $bnW['approvals'])<b>محجوب عن دورك</b>@else<b>{{ $bnH($bnW['approvals']['avg_h']) }}</b> ({{ $bnW['approvals']['decided_n'] }} حُسم في النافذة{{ $bnW['approvals']['capped'] ? ' — عيّنة بسقف ' . \App\Support\Workforce\ExecutionStats::WAIT_SAMPLE_CAP : '' }})@endif</p></header>
    <ol>@foreach ($bnG as [$gL, $gN, $gS])<li class="{{ $gN ? '' : 'free' }}" style="--g:{{ round(($gN ?? 0) / $bnMax * 34) }}px"><span class="gate" aria-hidden="true"></span><b>{{ $wfN($gN) }}</b><span>{{ $gL }}</span>@if ($gS)<small>{{ $gS }}</small>@endif</li>@endforeach</ol>

    <div class="names">
        @if (count($bnS['rows']))
            <div>
                <div class="sub"><b>الأقدمُ ركوداً:</b></div>
                @foreach ($bnS['rows'] as $bnT)
                    <div class="sub">🕸️ @if (hub_can($wfU, 'tasks', 'v'))<a href="{{ route('m.show', ['tasks', $bnT['id']]) }}">{{ $bnT['title'] }}</a>@else{{ $bnT['title'] }}@endif
                        — {{ $bnT['days'] }} يوماً بلا مساس{{ $bnT['assignee'] ? ' (' . $bnT['assignee'] . ')' : '' }}</div>
                @endforeach
            </div>
        @endif
        @if (count($bnR['rows']))
            <div>
                <div class="sub"><b>الأكثرُ ارتداداً:</b></div>
                @foreach ($bnR['rows'] as $bnRt)
                    <div class="sub">🔁 @if (hub_can($wfU, 'tickets', 'v'))<a href="{{ route('m.show', ['tickets', $bnRt['id']]) }}">{{ $bnRt['subject'] }}</a>@else{{ $bnRt['subject'] }}@endif — أُعيد فتحُها {{ $bnRt['n'] }} مرة</div>
                @endforeach
            </div>
        @endif
    </div>
</section>

@php $bnDm = max(1, ...collect($bn['dwell']['rows'])->pluck('avg_h')->map(fn ($v) => (float) $v)->push(1)->all()); @endphp
<section class="pe-depts">
    <div>
        <h3>مكوث الحالات <small>من قيود التدقيق في النافذة ({{ $bn['dwell']['sample'] }} قيدَ تغييرِ حالة{{ $bn['dwell']['capped'] ? ' — عيّنة بسقف ' . \App\Support\Workforce\ExecutionStats::DWELL_SAMPLE_CAP . ' لكل وحدة' : '' }})</small></h3>
    </div>
    <div class="tblwrap">
    <table class="tbl">
        <thead><tr><th>الوحدة</th><th>الحالة</th><th>سجلّات</th><th>متوسط المكوث</th><th>أطول مكوث</th></tr></thead>
        <tbody>
        @forelse (array_slice($bn['dwell']['rows'], 0, 10) as $bnD)
            <tr>
                <td class="sub">{{ ['tasks' => 'المهام', 'tickets' => 'التذاكر'][$bnD['module']] ?? $bnD['module'] }}</td>
                <td><b>{{ $bnD['status'] }}</b>@if ($bnD['open']) <span class="sub">({{ $bnD['open'] }} فيها الآن)</span>@endif</td>
                <td>{{ $bnD['n'] }}</td>
                <td><span class="bar" style="--v:{{ round((float) $bnD['avg_h'] / $bnDm * 100) }}%"><i></i>{{ $bnH($bnD['avg_h']) }}</span></td>
                <td class="sub">{{ $bnH($bnD['max_h']) }}</td>
            </tr>
        @empty
            @include('partials.empty', ['colspan' => 5, 'icon' => '⏳',
                'text' => $bn['hid']['tasks'] || $bn['hid']['tickets'] ? 'حالاتُ ' . implode(' و', array_filter([$bn['hid']['tasks'] ? 'المهام' : null, $bn['hid']['tickets'] ? 'التذاكر' : null])) . ' محجوبة عن دورك.'
                    : 'لا تغييراتِ حالةٍ مسجَّلةً في هذه النافذة — المكوثُ يُقاس من قيود التدقيق حين تقع'])
        @endforelse
        </tbody>
    </table>
    </div>
</section>

<div class="pe-two">
<section class="pe-said">
    <h3>أكثر المعوّقات تكراراً <small>كما كتبها الفريق</small></h3>
    @if (count($bn['blockers']['rows']))
        @foreach ($bn['blockers']['rows'] as $bnB)
            <blockquote class="{{ $bnB['n'] >= 3 ? 'x3' : ($bnB['n'] >= 2 ? 'x2' : '') }}"><b>×{{ $bnB['n'] }}</b><p>{{ $bnB['text'] }}<small>{{ $bnB['source'] }}</small></p></blockquote>
        @endforeach
        @if ($bn['blockers']['total'] > count($bn['blockers']['rows']))
            <div class="sub" style="margin-top:6px">و{{ $bn['blockers']['total'] - count($bn['blockers']['rows']) }} معوّقاً آخر أقلَّ تكراراً في النافذة.</div>
        @endif
    @elseif (! $bn['blockers']['hid'])
        @include('partials.empty', ['icon' => '🚧', 'text' => 'لا معوّقاتٍ مدوَّنةً في هذه النافذة — تظهر هنا حين يذكرها الفريق في تقارير العمل أو أسباب التأخير'])
    @endif
    @if ($bn['blockers']['hid'])<p class="sub">محجوب عن دورك: {{ implode(' و', $bn['blockers']['hid']) }}.</p>@endif
</section>

<section class="pe-said">
    <h3>إشارات مركز الفعل</h3>
    @if ($bnSigN)
        <div class="names">
            @foreach ([['proj.stalled', '🕸️', 'مشاريع راكدة'], ['proj.blockers', '🚧', 'حواجب مبلَّغة'], ['sla.breach', '⏱️', 'خرق SLA']] as [$bnK, $bnI, $bnL])
                @if (count($bnSig[$bnK]))
                    <div>
                        <div class="sub"><b>{{ $bnI }} {{ $bnL }} ({{ count($bnSig[$bnK]) }}):</b></div>
                        @foreach (array_slice($bnSig[$bnK], 0, 5) as $bnE)
                            <div class="sub"><span class="bdg {{ $bnE['sev'] === 'حرج' ? 'bad' : 'wn' }}">{{ $bnE['sev'] }}</span>
                                @if ($bnE['url'])<a href="{{ $bnE['url'] }}">{{ $bnE['title'] }}</a>@else{{ $bnE['title'] }}@endif</div>
                        @endforeach
                    </div>
                @endif
            @endforeach
        </div>
    @else
        @include('partials.empty', ['icon' => '📡', 'text' => $bn['signals_masked'] ? 'لا إشاراتِ حيّةً الآن فيما يظهر لك' : 'لا إشاراتِ ركودٍ أو حواجبَ أو خرقِ SLA حيّةً الآن في مركز الفعل'])
    @endif
    @if ($bn['signals_masked'])<p class="sub">محجوب عن دورك: {{ implode('، ', $bn['signals_masked']) }}.</p>@endif
</section>
</div>

<details class="pe-how"><summary>كيف تقرأ هذه الأرقام؟</summary>
    <p>
        <b>أُنجز</b> و<b>الالتزام</b> من ختم الإنجاز (<span class="mono ltr">completed_at</span>) الذي يُسجَّل لحظةَ دخول المهمة حالةَ الإنجاز — فتعديلُ مهمةٍ منجزةٍ لاحقاً لا يقلب التاريخ.<br>
        <b>المفتوح/المنتهي</b> بقاموس الحالات الموحّد (<span class="mono ltr">hub_open_scope</span>) — الرقمُ هنا هو نفسُه في كل الشاشات.<br>
        <b>خرق SLA</b> بسياسة الدعم نفسِها (أولوية ← مهلة استجابةٍ وحلّ)، على تذاكر النافذة بسقفِ عيّنةٍ معلَن.<br>
        <b>ميزان الحمل</b> من لوحة القدرات: الحملُ = الساعاتُ المقدَّرة للمهام المفتوحة ÷ المتاح، والمتاحُ يخصم العطلَ والإجازات المعتمدة.<br>
        <b>مكوث الحالات</b> من قيود التدقيق داخل النافذة: كلُّ قيدٍ يحمل حالةً هو لحظةُ دخولها، والمكوثُ ما بين قيدين — والفاصلُ الأخير يُقاس حتى الآن إلا في حالةٍ منتهية. والعيّنةُ مسقوفةٌ <b>لكل وحدةٍ على حدة</b> كي لا تبتلع وحدةٌ نشطةٌ السقفَ فتختفي أختُها من الجدول بلا كلمة.<br>
        <b>المعوّقات</b> نصوصُ الفريق حرفياً (تقاريرُ العمل وأسبابُ التأخير — الأسبابُ بتاريخ آخرِ تحديثٍ لأن العمود بلا ختمِ وقتٍ خاص)، و<b>إعادةُ الفتح</b> عدّادٌ تراكميّ يُختم لحظةَ الارتداد.<br>
        <b>إشارات مركز الفعل</b> (مشاريعُ راكدة، حواجبُ، خرقُ SLA) تُقرأ من محرّكها القائم كما هي — فلا يقول مركزُ الفعل شيئاً وهذه الشاشةُ شيئاً آخر.<br>
        🚫 لا تدخل زياراتُ الصفحات ولا أيُّ درجةٍ أمنية في هذه الأرقام، ولا يُرتَّب موظفٌ بنشاطه الشخصي — هذه شاشةُ تنفيذٍ لا مراقبة.
    </p></details>
@endsection
