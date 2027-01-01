@extends('layouts.app')
@section('title', 'مركز الجودة والإنجاز')
@section('content')
@php
    use App\Support\Platform\Severity;
    $qcNum = fn ($v, int $d = 0) => $v === null ? '—' : number_format((float) $v, $d);
    $qcPct = fn ($v) => $v === null ? '—' : $v . '٪';
    /* (§49 · §25 — لا طريقَ مسدود) التبويباتُ غيرُ «البيانات» تُقرأ لحاملِ راية
       المتابعة، وأرقامُها أرقامُ منشأةٍ يحقّ له. أمّا وجهاتُ الوحدات (المشكلات ·
       لوحة الأهداف · لوحة الدعم) فبمصفوفة القارئ لا برايته — فالرقمُ يبقى ويسقط
       الرابطُ وحدَه لمن لا يفتحه. (تبويبُ البيانات للمالك، وروابطُه سليمةٌ فيه.) */
    $qcU = auth()->user();
    $qcMod = fn (string $m, ...$args) => hub_can($qcU, $m, 'v') ? route(...$args) : null;
@endphp

<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span><b>مركز الجودة والإنجاز</b></nav>
        <h2>🧹 مركز الجودة والإنجاز</h2>
        <div class="sub">
            كلُّ رقمٍ من محرّكه وحدَه — ولا درجةَ مركّبةٌ تجمعها
        </div>
    </div>
    <a class="btn ghost sm" href="{{ request()->url() . '?' . http_build_query(collect(request()->query())->filter(fn ($v) => ! is_array($v))->all() + ['fresh' => 1]) }}">🔄 أعد الحساب</a>
</div>

@include('partials.cc.tabs', ['active' => $tab, 'tabs' => collect($tabs)
    ->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all()])

@if (in_array($tab, ['overview', 'execution'], true))
    @include('partials.timerange', ['range' => $range])
@endif

@if (! empty($at))
    <div style="margin:8px 0">@include('partials.cc.freshness', ['at' => $at, 'ttl' => $ttl])</div>
@endif

{{-- ═══════════ ① النظرة التنفيذية (spec §6.1 · §12) ═══════════
     ثمانيةُ أرقام، كلٌّ من محرّكه: جودةُ البيانات · إنجازُ العمل · الالتزام ·
     المتأخّر · مؤشّراتٌ على الهدف · تقدّمُ الأهداف · مشكلاتٌ حرجة · اتّجاهُ
     التحسّن. و**ما لا يُقاس يُكتب «—» لا صفراً**: صفرٌ مكانَ قياسٍ لم يقع
     يرسم انهياراً لم يحدث، ويُقرأ حكماً وهو غياب. --}}
@if ($tab === 'overview')
    @php $qcItems = [
        ['label' => '🎯 جودة البيانات', 'value' => $qcPct($ov['quality']['score']),
         'tone' => $ov['quality']['score'] >= 95 ? 'ok' : ($ov['quality']['score'] >= 80 ? 'wn' : 'bad'),
         'sub' => number_format($ov['quality']['defects']) . ' نقصاً في ' . $ov['quality']['checks'] . ' فحصاً',
         'url' => hub_is_owner() ? route('quality.index', ['tab' => 'data']) : null,
         'hint' => 'DataQuality::scan — الدرجة = ١٠٠ − (النواقص ÷ السجلات)'],

        ['label' => '✅ إنجاز العمل',
         'value' => $ov['completion']['value'] === null ? '—' : $qcNum($ov['completion']['value'], 1) . '٪',
         'tone' => $ov['completion']['kpi']['tone'] ?? '',
         'sub' => $ov['completion']['kpi']
            ? 'الهدف ' . $qcNum($ov['completion']['kpi']['target'], 0) . '٪'
            : 'لا مؤشّرَ إنجازٍ معرَّف بعد',
         'url' => route('kpis.index'),
         'hint' => $ov['completion']['kpi']['explain'] ?? 'يُقرأ من مؤشّرات KPI — لا عدٌّ ثانٍ للمهامّ'],

        ['label' => '⏱️ الالتزام بالمواعيد', 'value' => $ov['overdue'] === null ? 'محجوب' : $qcPct($ov['ontime']['pct']),
         'tone' => $ov['ontime']['pct'] === null ? '' : ($ov['ontime']['pct'] >= 80 ? 'ok' : ($ov['ontime']['pct'] >= 50 ? 'wn' : 'bad')),
         'sub' => $ov['overdue'] === null ? 'محجوب عن دورك' : $ov['ontime']['on_time'] . ' من ' . $ov['ontime']['with_due'] . ' لها موعد',
         'url' => route('quality.index', ['tab' => 'execution']),
         'hint' => 'ExecutionStats — من ختم completed_at لا من آخر تعديل'],

        ['label' => '🔥 مهامّ متأخّرة', 'value' => $ov['overdue'] === null ? 'محجوب' : number_format($ov['overdue']),
         'tone' => $ov['overdue'] === null ? '' : ($ov['overdue'] ? 'bad' : 'ok'),
         'sub' => $ov['open'] === null ? 'محجوب عن دورك' : 'من ' . number_format($ov['open']) . ' مفتوحة الآن',
         'url' => route('quality.index', ['tab' => 'execution']),
         'hint' => 'لقطةُ اللحظة لا نافذة: المتأخّرُ اليومَ متأخّرٌ أيّاً كانت الكبسولة'],

        ['label' => '📊 مؤشّرات على الهدف',
         'value' => $ov['kpis']['total'] ? $ov['kpis']['on'] . '/' . $ov['kpis']['total'] : '—',
         'tone' => $ov['kpis']['off'] ? 'bad' : ($ov['kpis']['warn'] ? 'wn' : 'ok'),
         'sub' => $ov['kpis']['total']
            ? $ov['kpis']['off'] . ' خارج الهدف · ' . ($ov['kpis']['dead'] + $ov['kpis']['nodata']) . ' لا يُقاس'
            : 'لا مؤشّرات بعد',
         'url' => route('quality.index', ['tab' => 'kpi']),
         'hint' => 'KpiCentre — «لا يُقاس» خانةٌ قائمةُ الذات لا «على الهدف»'],

        ['label' => '🎯 تقدّم الأهداف', 'value' => $ov['okr']['measured'] === null ? 'محجوب' : $qcPct($ov['okr']['avg']),
         'tone' => $ov['okr']['avg'] === null ? '' : ($ov['okr']['avg'] >= 70 ? 'ok' : ($ov['okr']['avg'] >= 40 ? 'wn' : 'bad')),
         'sub' => $ov['okr']['measured'] === null ? 'نسبُ الأهداف محجوبة عن دورك'
            : $ov['okr']['measured'] . ' مقيسٌ من ' . $ov['okr']['n'] . ($ov['okr']['behind'] === null ? '' : ' · ' . $ov['okr']['behind'] . ' متأخّرٌ عن وتيرته'),
         'url' => route('quality.index', ['tab' => 'okr']),
         'hint' => 'hub_okr_board — المصدرُ الواحد للنسبة في كلّ الشاشات'],

        ['label' => '⚠️ مشكلاتٌ حرجة', 'value' => number_format($ov['risks']['critical']),
         'tone' => $ov['risks']['critical'] ? 'bad' : 'ok',
         'sub' => 'من ' . $ov['risks']['listed'] . ' في رأس طابور المخاطر',
         'url' => $qcMod('issues', 'm.index', 'issues'),
         'hint' => 'CeoBoard::risks — رأسُ الطابور المفتوح بنطاق القارئ وصلاحيته، لا إحصاءُ الكلّ'],

        ['label' => '📈 اتّجاه التحسّن',
         'value' => $ov['improve']['delta'] === null ? '—'
            : ($ov['improve']['delta'] > 0 ? '▲ ' : ($ov['improve']['delta'] < 0 ? '▼ ' : '')) . abs($ov['improve']['delta']),
         'tone' => $ov['improve']['delta'] === null ? '' : ($ov['improve']['delta'] > 0 ? 'ok' : ($ov['improve']['delta'] < 0 ? 'bad' : '')),
         'sub' => $ov['improve']['delta'] === null
            ? ($ov['improve']['points'] ? 'لقطةٌ واحدة — الاتّجاه باللقطة الثانية' : 'لا لقطات بعد')
            : 'نقطةَ جودةٍ عبر ' . $ov['improve']['points'] . ' لقطة',
         'url' => route('quality.index', ['tab' => 'trends']),
         'hint' => 'DataQuality::history — فرقُ الدرجة بين أوّل لقطةٍ وآخرها'],
    ];
        $qcScale = [$ov['quality']['score'], $ov['completion']['value'], $ov['ontime']['pct'],
            $ov['open'] ? round($ov['overdue'] * 100 / $ov['open']) : null,
            $ov['kpis']['total'] ? round($ov['kpis']['on'] * 100 / $ov['kpis']['total']) : null, $ov['okr']['avg'], null, null];
        $qcZones = [['البيانات', 'هل نثق بما سُجّل؟', 'petrol', [0, 7]], ['العمل', 'هل يُنجَز في وقته؟', 'aqua', [1, 2, 3]], ['الغايات', 'هل نقترب منها؟', 'violet', [4, 5, 6]]];
    @endphp

    <div class="tc-map">
        @foreach ($qcZones as [$zl, $zq, $zh, $zi])
            <section class="{{ 'h-' . $zh }}">
                <h3>{{ $zl }}<small>{{ $zq }}</small></h3>
                @foreach ($zi as $n => $ix)
                    @php $q = $qcItems[$ix]; $sc = $qcScale[$ix]; $tn = 't-' . (['ok' => 'ok', 'wn' => 'wn', 'bad' => 'bad'][$q['tone']] ?? 'g'); @endphp
                    @if ($q['url'])<a class="{{ $tn }} {{ $n ? '' : 'prime' }}" href="{{ $q['url'] }}" title="{{ $q['hint'] }}">@else<div class="{{ $tn }} {{ $n ? '' : 'prime' }}" title="{{ $q['hint'] }}">@endif
                        <span>{{ preg_replace('/^[^\p{Arabic}]+/u', '', $q['label']) }}</span>
                        <b>{{ $q['value'] }}</b>
                        @if ($sc !== null)<i aria-hidden="true" style="--w:{{ max(0, min(100, $sc)) }}%"></i>@endif
                        <small>{{ $q['sub'] }}</small>
                    @if ($q['url'])</a>@else</div>@endif
                @endforeach
            </section>
        @endforeach
    </div>

    {{-- المصارحةُ اللازمة (§6.1): المؤشّرُ يعدّ حالةَ إغلاقٍ واحدة بينما سجلُّ
         الوحدة يعرف غيرَها — نسبةٌ ناقصةٌ تبدو كاملةً أخطرُ من رقمٍ غائب. --}}
    @if (! empty($ov['completion']['gap']))
        <details class="tc-note"><summary>⚠️ «إنجاز العمل» يقيس جزءاً من المغلق</summary>
            <p>معادلةُ المؤشّر ترشّح حالةً واحدة، وسجلُّ المهامّ يعدّ
                {{ collect($ov['completion']['gap'])->map(fn ($s) => '«' . $s . '»')->implode(' و') }}
                حالةَ إغلاقٍ أيضاً (قاموس <span class="mono ltr">hub_closed_scope</span>) — فهي خارج البسط.
                والالتزامُ والمنجَزُ في تبويب <a href="{{ route('quality.index', ['tab' => 'execution']) }}">التنفيذ</a>
                محسوبان من ختم <span class="mono ltr">completed_at</span> الذي يُختم عند كلّ حالةِ إنجاز.</p>
        </details>
    @endif

    <section class="tc-plain">
        <h3>مسار درجة الجودة <small>من اللقطة اليومية نفسِها</small></h3>
        @include('partials.cc.trend', ['series' => $ov['improve']['series'], 'unit' => '٪',
            'empty' => 'لا لقطات بعد — تُكتب مع أتمتة الصباح، أو فوراً بـ hub:quality-snapshot'])
    </section>

    <details class="tc-note"><summary>من أين جاء كلُّ رقم</summary><p>
            لا رقمَ في هذه الشاشة محسوبٌ فيها: <b>جودةُ البيانات</b> من مسح <span class="mono ltr">DataQuality</span> ·
            <b>إنجازُ العمل</b> من مؤشّرات KPI · <b>الالتزامُ والمتأخّر</b> من <span class="mono ltr">ExecutionStats</span> ·
            <b>المؤشّرات</b> من <span class="mono ltr">KpiCentre</span> · <b>الأهداف</b> من <span class="mono ltr">hub_okr_board</span> ·
            <b>المخاطر</b> من لوح المالك · <b>الاتّجاه</b> من اللقطة اليومية.
            <br>و<b>لا درجةَ مركّبةٌ واحدة</b>: جمعُ ثمانيةِ مقاييسَ في رقمٍ بوزنٍ مخترع يُخفي أيَّها انهار.</p>
    </details>
@endif

{{-- ═══════════ ② تبويبُ البيانات — للمالك وحدَه ═══════════ --}}
@if ($tab === 'data')
    <section class="tc-dq {{ $totals['score'] >= 95 ? 't-ok' : ($totals['score'] >= 80 ? 't-wn' : 't-bad') }}">
        <div class="big"><span>درجة الجودة</span><b>{{ $totals['score'] }}٪</b><i aria-hidden="true" style="--w:{{ max(0, min(100, $totals['score'])) }}%"></i>
            <small>@if ($history['delta'] === null) أول قياس
                @elseif ($history['delta'] > 0) ▲ {{ $history['delta'] }} نقطة خلال شهرين
                @elseif ($history['delta'] < 0) ▼ {{ abs($history['delta']) }} نقطة — تراجُع
                @else مستقرة @endif</small></div>
        <dl>
            <div><dt>نواقص مفتوحة<small>في {{ $totals['checks'] }} فحصاً</small></dt><dd>{{ number_format($totals['defects']) }}</dd></div>
            <div><dt>أُصلح<small>منذ أول قياس</small></dt><dd>{{ $history['fixed'] !== null && $history['fixed'] > 0 ? number_format($history['fixed']) : '—' }}</dd></div>
            <div><dt>وحدات نظيفة<small>بلا أي نقص</small></dt><dd>{{ $totals['clean'] }}/{{ $totals['modules'] }}</dd></div>
            <div><dt>سجلات مفحوصة<small>آخر فحص {{ \Illuminate\Support\Carbon::parse($totals['at'])->diffForHumans() }}</small></dt><dd>{{ number_format($totals['rows']) }}</dd></div>
        </dl>
    </section>

    @if ($clean)
        @include('partials.empty', ['icon' => '🎉', 'text' => 'بياناتك نظيفة — لا مكررات ولا نواقص مكتشفة'])
    @endif

    @if ($mirror !== [])
    <section class="tc-heat">
        <h3>المستورد من أودو <small>ما يحتاج نظراً</small></h3>
        <ul class="sl-notes">@foreach ($mirror as $m)<li><a href="{{ $m['url'] }}">{{ $m['company'] }}، {{ $m['part'] }}</a> <span class="bdg {{ $m['tone'] }}">{{ $m['state'] }}</span>@if ($m['why'] !== null) {{ $m['why'] }}@endif</li>@endforeach</ul>
    </section>
    @endif

    {{-- الاحتفاء: ما اكتمل يُذكر كما يُذكر ما نقص --}}
    @php
        $cleanMods = collect($byMod)->filter(fn ($m) => $m['defects'] === 0)->sortByDesc('rows')->take(14);
        $near = collect($byMod)->filter(fn ($m) => $m['defects'] > 0 && $m['score'] >= 90)->sortByDesc('score')->take(6);
    @endphp
    {{-- خريطةُ الوحدات: كلُّ وحدةٍ خانةٌ بدرجتها، والأضعفُ أولاً. النقصُ يُكتب رقماً لا لوناً وحدَه --}}
    @if (count($byMod))
        <section class="tc-heat">
            <h3>خريطة الوحدات <small>الأضعف أولاً · أنظف الوحدات في آخرها</small></h3>
            @if ($near->isNotEmpty())
                <p class="tc-say">على وشك الاكتمال:
                    @foreach ($near as $mk => $m)<a class="bdg wn" href="{{ route('m.index', $mk) }}">{{ $m['label'] }} · بقي {{ number_format($m['defects']) }}</a> @endforeach
                </p>
            @endif
            <div>
                @foreach (collect($byMod)->sortBy('score') as $mk => $m)
                    <a href="{{ route('m.index', $mk) }}" class="{{ $m['score'] >= 95 ? 't-ok' : ($m['score'] >= 80 ? 't-wn' : 't-bad') }} {{ $m['defects'] ? '' : 'full' }}" style="--w:{{ max(0, min(100, $m['score'])) }}%">
                        <span>{{ $m['label'] }}</span><b>{{ $m['score'] }}٪</b><small>{{ $m['defects'] ? number_format($m['defects']) . ' نقصاً' : 'بلا نقص' }} · {{ number_format($m['rows']) }}</small></a>
                @endforeach
            </div>
            @if ($cleanMods->isEmpty())<p class="tc-none">لا وحدة اكتملت بعد — أول وحدةٍ تبلغ ١٠٠٪ تُذكر هنا.</p>@endif
        </section>
    @else
        <p class="tc-none">أنظف الوحدات: لا وحدات مفحوصة بعد.</p>
    @endif

    {{-- ═══════════ معاينةُ الدمج (WP-8.3 · spec §6.4 · §31) ═══════════
         الدمجُ فعلٌ لا رجعةَ فيه بنقرة، وكان يقع بلا أن يرى أحدٌ ما سيتحرّك.
         المعاينةُ **تقرأ ولا تكتب**: سببُ الترجيح والحقلُ المطابق، ومقارنةٌ جنباً
         إلى جنب، وعددُ المراجع لكل مرشَّح موزّعاً على وحداته، والفراغاتُ التي
         ستُملأ ومن أين. --}}
    @php $mp = session('mergePreview'); @endphp
    @if ($mp)
        <section class="tc-merge">
            <h3>👁 معاينة الدمج <small>لم يُكتب شيءٌ بعد</small></h3>
            <p class="sub">سببُ الترجيح: <b>{{ $mp['byLabel'] }}</b> · الحقلُ المطابق: <bdi class="mono ltr">{{ $mp['match'] }}</bdi></p>
            <div class="pair">
                @foreach ($mp['rows'] as $row)
                    <article class="{{ $row['role'] === 'keep' ? 'keep' : '' }}">
                        @if ($row['role'] === 'keep')<span class="bdg ok">يبقى</span>@else<span class="bdg wn">يُدمج</span>@endif
                        <a href="{{ route('m.show', ['clients', $row['id']]) }}" target="_blank" rel="noopener">{{ $row['name'] }}</a>
                        <dl>
                            <div><dt>البريد</dt><dd><bdi class="mono ltr">{{ $row['email'] ?: '—' }}</bdi></dd></div>
                            <div><dt>الهاتف</dt><dd><bdi class="mono ltr">{{ $row['phone'] ?: '—' }}</bdi></dd></div>
                            <div><dt>أُنشئ</dt><dd><bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($row['created_at'], 10, '') ?: '؟' }}</bdi></dd></div>
                            <div><dt>مراجعه</dt><dd><b>{{ number_format($row['refs']) }}</b>@if ($row['byMod'])<small> {{ collect($row['byMod'])->map(fn ($n, $l) => $l . ' ' . $n)->implode(' · ') }}</small>@endif</dd></div>
                        </dl>
                    </article>
                @endforeach
            </div>
            <p>ستُعاد <b>{{ number_format($mp['moving']) }}</b> إشارة إلى «{{ $mp['keepName'] }}»، والمدموجون إلى سلة المحذوفات (حذفٌ ناعمٌ قابلٌ للتراجع) بقيدِ تدقيقٍ باسمك.</p>
            @if ($mp['fill'])
                <p><b>فراغاتٌ ستُملأ في الباقي:</b>
                    {{ collect($mp['fill'])->map(fn ($f) => $f['label'] . ($f['value'] ? ' = ' . $f['value'] : '') . ' (من ' . $f['from'] . ')')->implode(' · ') }}</p>
            @endif
            <form method="POST" action="{{ route('quality.merge') }}">
                @csrf
                <input type="hidden" name="keep" value="{{ $mp['keep'] }}">
                <input type="hidden" name="ids" value="{{ implode(',', $mp['ids']) }}">
                <button class="btn sm" data-confirm="تنفيذ الدمج كما عُرض؟ يُكتب قيدُ تدقيقٍ والمدموجون إلى السلة.">🔀 نفّذ الدمج كما عُرض</button>
            </form>
        </section>
    @endif

    @if ($groups)
        @php $qcDupBy = \App\Http\Controllers\Web\QualityController::DUP_BY; @endphp
        <section class="tc-dups">
            <h3>عملاء يُرجّح تكرارهم <small>{{ count($groups) }} مجموعة</small></h3>
            <div class="sub" style="margin-bottom:10px">اختر السجل الأساسي ثم <b>عايِن</b> — المعاينة تقول كم إشارةً ستتحرك ولكل مرشّحٍ مراجعُه، ثم يُنفَّذ الدمج: تُعاد كل الإشارات (عقود، عروض، اجتماعات، قرارات، تعليقات) إلى الباقي، وتُملأ فراغاته من المدموجين، والمدموجون إلى سلة المحذوفات (قابل للتراجع) بقيدِ تدقيق.</div>
            @foreach ($groups as $ids => $g)
                <form method="POST" action="{{ route('quality.merge.preview') }}" class="twin">
                    @csrf
                    <input type="hidden" name="ids" value="{{ $ids }}">
                    <div class="sub" style="margin-bottom:6px">تشابه: {{ $qcDupBy[$g['by']] ?? $g['by'] }} ·
                        <bdi class="mono ltr">{{ $g['match'] }}</bdi></div>
                    @foreach ($g['rows'] as $i => $c)
                        <div class="one">
                            <label>
                                <input type="radio" name="keep" value="{{ $c['id'] }}" @checked($i === 0)>
                                <b>{{ $c['name'] }}</b>
                            </label>
                            {{-- bdi يعزل الأرقام والبريد عن إعادة الترتيب الثنائي — قرار الدمج لا رجعة فيه فلا يُقرأ رقم معكوساً --}}
                            <span class="sub"><bdi>{{ $c['email'] ?: '—' }}</bdi> · <bdi>{{ $c['phone'] ?: '—' }}</bdi> · أُنشئ <bdi>{{ $c['created_at'] ? \Illuminate\Support\Carbon::parse($c['created_at'])->format('Y-m-d') : '؟' }}</bdi></span>
                            <a class="btn ghost xs" href="{{ route('m.show', ['clients', $c['id']]) }}" target="_blank" rel="noopener">فحص ↗</a>
                        </div>
                    @endforeach
                    <div class="crow" style="gap:8px;margin-top:6px;flex-wrap:wrap">
                        <button class="btn sm">👁 عايِن قبل الدمج</button>
                        <button class="btn ghost sm" formaction="{{ route('quality.merge') }}"
                                data-confirm="دمجٌ بلا معاينة؟ الإشاراتُ تُعاد والمدموجون إلى السلة.">🔀 دمج مباشر</button>
                    </div>
                </form>
            @endforeach
        </section>
    @endif

    {{-- النواقص: مرتَّبةٌ بالشدّة قبل العدد، ولكلٍّ رابطٌ يفتح سجلاته بالضبط --}}
    @if ($checks)
        <section class="tc-gaps">
            <h3>النواقص <small>{{ count($checks) }} فحصاً مفتوحاً · الشدّة قبل العدد</small></h3>
            {{-- توزيعُ الشدّة (WP-8.2 · spec §6.3) — كلُّ رقمٍ مجموعُ سجلات فحوصِ تلك الشدّة --}}
            @php $dqSev = $totals['sev'] ?? []; @endphp
            @if (array_sum($dqSev))
                <ul class="mix">
                    @foreach (array_reverse(Severity::LEVELS) as $lvl)
                        @continue (empty($dqSev[$lvl]))
                        <li class="{{ 't-' . (Severity::TONE[$lvl] ?: 'g') }}" style="--g:{{ max(1, round($dqSev[$lvl] * 100 / array_sum($dqSev))) }}"><b>{{ number_format($dqSev[$lvl]) }}</b> {{ Severity::LABELS[$lvl] }}</li>
                    @endforeach
                </ul>
            @endif
            @foreach ($checks as $c)
                @php $dqLvl = $c['sev'] ?? \App\Support\Insights\DataQuality::severity($c); $dqPct = (int) round($c['count'] / max(1, $c['total']) * 100); @endphp
                <article class="{{ 't-' . (Severity::tone($dqLvl) ?: 'g') }}">
                    <div class="n"><b>{{ number_format($c['count']) }}</b><small>{{ $dqPct }}٪ من {{ number_format($c['total']) }}</small><i aria-hidden="true" style="--w:{{ $dqPct }}%"></i></div>
                    <div class="t"><p><span class="tc-lamp" title="الشدّة">{{ Severity::label($dqLvl) }}</span> <a href="{{ route('m.index', $c['module']) }}">{{ hub_mod($c['module'])['label'] ?? $c['module'] }}</a></p>
                        <h4>{{ $c['label'] }}</h4>
                        <p>{{ $c['why'] }}</p><p><b>العلاج:</b> {{ $c['fix'] }}</p></div>
                    <div class="s">
                        @foreach (array_slice($c['sample'], 0, 3) as $s)
                            <a href="{{ route('m.edit', [$c['module'], $s['id']]) }}">{{ \Illuminate\Support\Str::limit($s['name'], 26) }}</a>
                        @endforeach
                        <a class="btn ghost xs" href="{{ route('m.index', $c['module']) }}?qc={{ urlencode($c['key']) }}">افتح الـ{{ number_format($c['count']) }} ←</a>
                    </div>
                </article>
            @endforeach
            <details class="tc-note"><summary>ما الذي يُفحص؟</summary><p>الفحوص مشتقّةٌ من سجل الوحدات: حقلٌ مطلوبٌ فارغ · مرجعٌ معلّق · تاريخُ انتهاءٍ ناقص · بريدٌ أو رابطٌ فاسد · سجلٌ بلا شركة · حالةٌ خارج الخيارات — لكل وحدةٍ وكل حقل. مرجعٌ ماليٌّ واحدٌ مكسور يسبق آلافَ «بلا شركة».</p></details>
        </section>
    @endif

    {{-- درجة كل وحدة: أين نقف بالتفصيل --}}
    @if (count($byMod))
        <details class="tc-ledger">
            <summary>جدول الوحدات بالاتّجاه وعمر النقص</summary>
            <div class="tblwrap"><table class="tbl">
                <thead><tr><th scope="col">الوحدة</th><th scope="col">السجلات</th><th scope="col">النواقص</th>
                           <th scope="col">الأشدّ</th><th scope="col">الفحوص المفتوحة</th>
                           <th scope="col">الاتّجاه</th><th scope="col">أوّل رصد</th><th scope="col">الدرجة</th></tr></thead>
                <tbody>
                @foreach ($byMod as $mk => $m)
                    @php $t = $dqTrend[$mk] ?? null; @endphp
                    <tr>
                        <td><a href="{{ route('m.index', $mk) }}">{{ $m['label'] }}</a></td>
                        <td class="mono">{{ number_format($m['rows']) }}</td>
                        <td class="mono">{{ $m['defects'] ? number_format($m['defects']) : '—' }}</td>
                        <td>
                            @if (! empty($m['worst']))
                                <span class="bdg {{ Severity::tone($m['worst']) }}">{{ Severity::label($m['worst']) }}</span>
                            @else
                                <span class="sub">—</span>
                            @endif
                        </td>
                        <td class="mono sub">{{ $m['checks'] ?: '—' }}</td>
                        {{-- الاتّجاه: فرقُ النواقص عن أوّل لقطة. ولقطةٌ واحدة تُعرَض «—»
                             لا «٠» — قياسٌ لم يقع ليس تغيّراً قيمتُه صفر. --}}
                        <td>
                            @if (! $t || $t['delta'] === null)
                                <span class="sub" title="لقطةٌ واحدة أو لا لقطة — لا اتّجاه بعد">—</span>
                            @elseif ($t['delta'] > 0)
                                <span class="bdg bad" title="ازداد النقص عن أوّل لقطة">▲ {{ number_format($t['delta']) }}</span>
                            @elseif ($t['delta'] < 0)
                                <span class="bdg ok" title="أُغلق من النقص منذ أوّل لقطة">▼ {{ number_format(abs($t['delta'])) }}</span>
                            @else
                                <span class="bdg g">ثابتة</span>
                            @endif
                        </td>
                        {{-- أوّلُ رصد: من أوّل لقطةٍ ظهر فيها نقص. ووحدةٌ أُغلق نقصُها
                             لا يُنسب إليها «عمرُ نقصٍ» جارٍ — تاريخٌ لا حالة. --}}
                        <td class="sub">
                            @if ($t && $t['first_seen'] && $m['defects'])
                                <bdi class="mono ltr">{{ substr($t['first_seen'], 0, 10) }}</bdi>
                                <div class="sub">
                                    @if ($t['age_days'] > 0) عمرُ النقص {{ number_format($t['age_days']) }} يوماً
                                    @else رُصد اليوم @endif
                                </div>
                            @elseif ($t && $t['first_seen'])
                                <span class="bdg ok">أُغلق</span>
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            <span class="bdg {{ $m['score'] >= 95 ? 'ok' : ($m['score'] >= 80 ? 'wn' : 'bad') }}">{{ $m['score'] }}٪</span>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </details>
    @endif

    <details class="tc-note"><summary>كيف تُحسب الدرجة</summary>
        <p>
            <b>الدرجة</b> = ١٠٠ − (النواقص ÷ السجلات). و<b>الفحوص مشتقّة من سجل الوحدات</b> لا مكتوبةً بيد،
            فأي حقلٍ جديد تُضيفه يدخل الفحص تلقائياً.<br>
            <b>اللقطة اليومية</b> تُكتب مع أتمتة الصباح في السلسلة الزمنية — بها وحدها يصير للجودة تاريخٌ يُقاس عليه الإنجاز.
            وللقياس فوراً: <span class="mono ltr">php artisan hub:quality-snapshot</span>
        </p>
    </details>
@endif

{{-- ═══════════ ③ تبويبُ التنفيذ (WP-8.4 · §6.5–§6.8) ═══════════ --}}
@if ($tab === 'execution')
    @php $x = $ex['summary']; @endphp
    @php $fl = $ex['flow']; $tk = $ex['tickets'];
        $qcT = fn ($v, $a, $b) => $v === null ? 't-g' : ($v >= $a ? 't-ok' : ($v >= $b ? 't-wn' : 't-bad'));
        $qcH = $ex['hid'];
        $qcN = fn ($v) => $v === null ? 'محجوب' : number_format($v);
        $qcOf = fn ($a, $b, $end = '') => $b === null ? 'محجوب عن دورك' : $a . ' من ' . $b . $end; @endphp
    {{-- نهرُ التنفيذ: من الخطّة إلى الإنجاز، وما احتجزه الطريق --}}
    <section class="tc-river">
        <ol>
            <li class="t-g" title="الخطّةُ كما كُتبت — بأيّ حالةٍ كانت"><b>{{ $qcN($x['planned']['n']) }}</b><span>مخطَّط في المدى</span><small>موعدُها داخل النافذة</small></li>
            <li class="t-g"><b>{{ number_format($fl['created']) }}</b><span>أُنشئت</span><small>{{ $range->label() }}</small></li>
            <li class="{{ $qcT($x['planned']['pct'], 80, 50) }}" title="يُقاس على المجموعة نفسِها لا بقسمةِ مجموعتين مختلفتين"><b>{{ $qcH['due'] ? 'محجوب' : $qcPct($x['planned']['pct']) }}</b><span>أُنجز من المخطَّط</span><small>{{ $qcOf($x['planned']['done'], $x['planned']['n']) }}</small></li>
            <li class="{{ $qcT($x['on_time']['pct'], 80, 0) }}"><b>{{ $qcH['due'] ? 'محجوب' : $qcPct($x['on_time']['pct']) }}</b><span>الالتزام بالموعد</span><small>{{ $qcOf($x['on_time']['on_time'], $x['on_time']['with_due'], ' لها موعد') }}</small></li>
            <li class="t-ok"><b>{{ $qcN($fl['completed']) }}</b><span>أُنجزت</span><small>{{ $qcH['tasks'] ? 'محجوب عن دورك' : $qcNum($x['throughput']['per_week'], 2) . ' مهمّةً في الأسبوع · ' . $x['completed'] . ' في المدى' }}</small></li>
        </ol>
        <ul>
            <li class="{{ $x['overdue'] === null ? 't-g' : ($x['overdue'] ? 't-bad' : 't-ok') }}"><b>{{ $qcN($x['overdue']) }}</b> متأخّرة الآن <small>لقطةُ اللحظة لا نافذة</small></li>
            <li class="{{ $x['blocked'] ? 't-wn' : 't-g' }}"><b>{{ $qcN($x['blocked']) }}</b> متوقّفة <small>حالةٌ معلَنة في السجل</small></li>
            <li class="{{ $fl['reopened']['n'] ? 't-wn' : 't-g' }}"><b>{{ $qcN($fl['reopened']['n']) }}</b> أُعيد فتحها <small>من أثر التدقيق</small></li>
        </ul>
    </section>

    <div class="tc-two">
        <section class="tc-span">
            <h3>زمن الدورة <small>من الإنشاء إلى الإنجاز، بالأيام</small></h3>
            @if ($fl['cycle'] === null)<p class="sub">زمنُ الدورة محجوب عن دورك: يُحسب من حالات المهام.</p>@else
            @php $cy = $fl['cycle']; $cw = max(0.1, (float) ($cy['worst'] ?? 0)); $cp = fn ($v) => $v === null ? 0 : max(0, min(100, round($v * 100 / $cw))); @endphp
            @if ($cy['median'] !== null)
                <div class="axis" aria-hidden="true"><i style="--w:{{ $cp($cy['median']) }}%"></i><s style="--w:{{ $cp($cy['avg']) }}%"></s></div>
            @endif
            <dl>
                <div><dt>الوسيط</dt><dd>{{ $qcNum($cy['median'], 1) }} يوماً</dd></div>
                <div><dt>المتوسط</dt><dd>{{ $qcNum($cy['avg'], 1) }} يوماً</dd></div>
                <div><dt>الأسرع / الأبطأ</dt><dd>{{ $qcNum($cy['best'], 1) }} / {{ $qcNum($cy['worst'], 1) }}</dd></div>
            </dl>
            <p class="sub">الوسيطُ بجانب المتوسّط لأن مهمّةً عالقةً سنةً تسحب المتوسّطَ وحدَه. العيّنة {{ number_format($cy['n']) }} مهمّة{{ $cy['capped'] ? ' — مقصوصةٌ عند ' . $cy['cap'] : '' }}.</p>
            @endif
        </section>
        <section class="tc-span">
            <h3>جودة التذاكر <small>{{ number_format($tk['opened']) }} فُتحت{{ $tk['resolved'] === null ? '' : ' · ' . number_format($tk['resolved']) . ' حُلّت' }}</small></h3>
            @if ($tk['sla'])<p class="{{ $qcT($tk['sla']['pct'], 90, 70) }}"><span class="tc-lamp">التزام SLA {{ $qcPct($tk['sla']['pct']) }}</span> <small>{{ $tk['sla']['met'] }} من {{ $tk['sla']['of'] }} لها لحظةُ حل</small></p>
            @else<p class="sub">التزام SLA محجوب عن دورك.</p>@endif
            @if ($tk['resolution'] === null)<p class="sub">أزمنةُ الردّ والحلّ محجوبة عن دورك.</p>@else
            <dl>
                <div><dt>أوّل ردّ (وسيط)</dt><dd>{{ $qcNum($tk['response']['median_h'], 1) }} س</dd></div>
                <div><dt>الحل (وسيط)</dt><dd>{{ $qcNum($tk['resolution']['median_h'], 1) }} س</dd></div>
                <div><dt>أُعيد فتحها، تراكميّاً</dt><dd>{{ number_format($tk['reopened']['n'] ?? 0) }}</dd></div>
            </dl>
            @endif
            @if ($tk['capped'])<p class="sub">العيّنة مقصوصةٌ عند {{ $tk['cap'] }} تذكرة — المعروضُ جزءٌ مُعلَن لا الكلّ.</p>@endif
        </section>
    </div>

    <section class="tc-plain">
        <h3>تنفيذ المشاريع <small>{{ $ex['projects']['risk_rule'] }}</small></h3>
        @if (empty($ex['projects']['rows']))
            @include('partials.empty', ['icon' => '🏗️', 'text' => $qcH['projects'] ? 'حالةُ المشاريع محجوبة عن دورك.' : 'لا مشاريعَ مفتوحة — لا صفَّ يُعرض ولا صفرٌ يُخترع'])
        @else
            <ol class="tc-proj">
                @foreach ($ex['projects']['rows'] as $p)
                    <li class="{{ 't-' . (Severity::tone($p['risk']['sev']) ?: 'g') }}">
                        <div><a href="{{ route('m.show', ['projects', $p['id']]) }}">{{ $p['name'] }}</a><small>{{ $p['status'] ?: '—' }} · {{ $p['owner'] ?: 'بلا مدير' }}</small></div>
                        <div class="load" aria-hidden="true">@if ($p['tasks'] && $p['completed'] !== null && $p['overdue'] !== null)<i class="a" style="--g:{{ $p['completed'] }}"></i><i class="b" style="--g:{{ $p['overdue'] }}"></i><i class="c" style="--g:{{ $p['blocked'] }}"></i><i style="--g:{{ max(0, $p['tasks'] - $p['completed'] - $p['overdue'] - $p['blocked']) }}"></i>@endif</div>
                        <p>{{ $p['tasks'] === null ? 'المهام محجوبة' : number_format($p['tasks']) . ' مهمّة' }}{{ $p['completed'] === null ? '' : ' · أُنجز ' . number_format($p['completed']) . ' في المدى' }} @if ($p['overdue']) · <b>{{ number_format($p['overdue']) }} متأخّرة</b>@endif @if ($p['blocked']) · {{ number_format($p['blocked']) }} متوقّفة @endif @if ($p['blockers']) · {{ number_format($p['blockers']) }} معوّقات @endif</p>
                        <span class="tc-lamp">{{ $ex['projects']['blind'] && ! $p['risk']['flags'] ? 'بعضُ علامات الخطر محجوبة' : Severity::label($p['risk']['sev']) }}@if ($p['risk']['flags'])<small>{{ implode(' · ', $p['risk']['flags']) }}</small>@endif</span>
                    </li>
                @endforeach
            </ol>
            @if ($ex['projects']['capped'])<p class="sub">أحدثُ {{ $ex['projects']['cap'] }} مشروعاً مفتوحاً — العيّنةُ معلَنةُ المعنى.</p>@endif
        @endif
    </section>
@endif

{{-- ═══════════ ④ تبويبُ المؤشّرات (WP-8.5 · §6.9) ═══════════ --}}
@if ($tab === 'kpi')
    @php
        $H = \App\Support\Insights\KpiCentre::HEALTH;
        $hTone = ['on' => 'ok', 'warn' => 'wn', 'off' => 'bad', 'dead' => 'wn', 'nodata' => 'g', 'notarget' => 'g'];
    @endphp
    {{-- طيفُ المؤشّرات: كلُّ مؤشّرٍ حبّةٌ في حالته — العدُّ مكتوبٌ بجانبها --}}
    <section class="tc-band">
        <h3><b>{{ $kpiSum['total'] }}</b> مؤشّراً نشطاً <small>في اللوحات والملخّص</small></h3>
        <ul>
            @foreach ([[$H['on'], $kpiSum['on'], 't-ok', ''], [$H['warn'], $kpiSum['warn'], 't-wn', ''], ['خارج الهدف', $kpiSum['off'], 't-bad', ''], ['لا يُقاس', $kpiSum['dead'] + $kpiSum['nodata'], 't-g', 'فلترٌ لا يطابق سجلّ وحدته، أو معادلةٌ لا تُحسب'], ['بلا هدف', $kpiSum['notarget'], 't-g', 'لا يُحكم عليه']] as [$l, $v, $tn, $w])
                <li class="{{ $tn }}"><b>{{ $v }}</b><span>{{ $l }}@if ($w)<small>{{ $w }}</small>@endif</span><i aria-hidden="true">@for ($n = 0; $n < min(40, $v); $n++)<u></u>@endfor</i></li>
            @endforeach
        </ul>
    </section>

    <section class="tc-plain">
        <h3>خارج الهدف — وما لا يُقاس معه <small>الانحراف بإشارة الاتجاه: الموجبُ دائماً أفضل · التفصيل في <a href="{{ route('kpis.index') }}">شاشة المؤشّرات</a></small></h3>
        @if (empty($kpiOff))
            @include('partials.empty', ['icon' => '✅',
                'text' => count($kpiRows) ? 'لا مؤشّر خارج هدفه الآن — وكلُّ فلترٍ يطابق سجلّ وحدته' : 'لا مؤشّرات معرَّفة بعد'])
        @else
            <ol class="tc-aim">
                @foreach ($kpiOff as $k)
                    @php $kMax = max(abs((float) $k['value']), abs((float) $k['target']), 0.0001); @endphp
                    <li class="{{ 't-' . ($hTone[$k['health']] ?? 'g') }}">
                        <div><b>{{ $k['name'] }}</b><small>{{ $k['owner'] ?: 'بلا مالك' }} · {{ $k['period'] ?: '—' }}</small><small class="mono">{{ $k['explain'] }}</small>
                            @foreach ($k['dead'] as $dead)<p class="t-wn"><span class="tc-lamp">فلترٌ لا يطابق السجل: «{{ $dead['status'] }}» في {{ $dead['label'] }} — {{ $dead['why'] }}</span></p>@endforeach</div>
                        <div class="aim">
                            @if ($k['value'] !== null && $k['target'] !== null && ! $k['foreign'])<i aria-hidden="true" style="--w:{{ round(abs((float) $k['value']) * 100 / $kMax) }}%;--at:{{ round(abs((float) $k['target']) * 100 / $kMax) }}%"></i>@endif
                            <span>القيمة <b>{{ $k['shown'] }}</b></span><span>الهدف <b>{{ $k['target_shown'] }}</b></span>
                            <span>الانحراف <b class="ltr">{{ $k['variance'] === null ? '—' : ($k['variance'] > 0 ? '+' : '') . \App\Support\Insights\KpiCentre::figure($k['variance'], $k['money'], $k['unit'], $k['kind']) }}</b>@if ($k['variance_pct'] !== null) ({{ $k['variance_pct'] }}٪)@endif</span>
                        </div>
                        <div><span class="tc-lamp">{{ $k['health_label'] }}</span>
                            <small>@if ($k['trend']['delta'] === null)<span title="نقطةٌ واحدة أو لا لقطة">لا اتّجاه بعد</span>@else{{ $k['trend']['dir'] === 'up' ? '↑' : ($k['trend']['dir'] === 'down' ? '↓' : '→') }} {{ \App\Support\Insights\KpiCentre::figure($k['trend']['delta'], $k['money'], $k['unit'], $k['kind']) }} · {{ $k['trend']['points'] }} نقطة@endif</small></div>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>
@endif

{{-- ═══════════ ⑤ تبويبُ الأهداف (WP-8.5 · §6.10) ═══════════ --}}
@if ($tab === 'okr')
    <section class="tc-climb {{ $okr['avg'] === null ? 't-g' : ($okr['avg'] >= 70 ? 't-ok' : ($okr['avg'] >= 40 ? 't-wn' : 't-bad')) }}" title="hub_okr_board — الرقمُ نفسُه في /okrs و/performance">
        <div><span>متوسّط التقدّم</span><b>{{ $okr['measured'] === null ? 'محجوب' : $qcPct($okr['avg']) }}</b><small>{{ $okr['measured'] === null ? 'النسبُ محجوبة عن دورك، والأهدافُ' : $okr['measured'] . ' مقيسٌ من' }} {{ $okr['n'] }}</small></div>
        <ul>
            @foreach ([['فات موعده', $okr['overdue'], 't-bad', ''], ['متعثّر', $okr['blocked'], 't-bad', 'حالةٌ معلنة في السجل'], ['راكد', $okr['stalled'], 't-wn', 'بلا قياسٍ منذ ' . $okr['stallDays'] . ' أيام'], ['متأخّرٌ عن وتيرته', $okr['behind'], 't-wn', ''], ['غير مقيس', $okr['unmeasured'], 't-g', 'لا يُنسب له ٠٪']] as [$l, $v, $tn, $w])
                <li class="{{ $v ? $tn : 't-g nil' }}"><b>{{ $v ?? 'محجوب' }}</b> {{ $l }}@if ($w) <small>{{ $w }}</small>@endif</li>
            @endforeach
        </ul>
    </section>

    <section class="tc-plain">
        <h3>أهدافٌ تحتاج نظرةً الآن <small>التسلسلُ الكامل في
            @if (hub_can($qcU, 'okrs', 'v'))<a href="{{ route('okrs.board') }}">شاشة الأهداف</a>@else<b>شاشة الأهداف</b>@endif</small></h3>
        @if (empty($okr['attention']))
            @include('partials.empty', ['icon' => '✅',
                'text' => $okr['hid']['status'] || $okr['hid']['pct'] ? 'أعلامُ الأهداف محجوبة عن دورك.' : ($okr['n'] ? 'لا هدفَ عليه علَمٌ الآن' : 'لا أهدافَ معرَّفة بعد')])
        @else
            <ol class="tc-goals">
                @foreach ($okr['attention'] as $o)
                    <li class="{{ $o['overdue'] || $o['blocked'] ? 't-bad' : 't-wn' }}">
                        <div><a href="{{ route('m.show', ['okrs', $o['o']->id]) }}">{{ \App\Support\Platform\Modules\FieldMask::title('okrs', $o['o']) }}</a><small>{{ $o['level'] }} · {{ $okr['hid']['owner'] ? 'المالك محجوب' : ($o['owner'] ?: 'بلا مالك') }}@if ($o['project']) · {{ $o['project'] }}@endif</small></div>
                        <div class="run"><i aria-hidden="true" style="--w:{{ (int) $o['pct'] }}%"></i><span>{{ $okr['hid']['pct'] ? 'محجوب' : ($o['pct'] === null ? 'غير مقيس' : $o['pct'] . '٪') }}</span><span>الاستحقاق <bdi class="mono ltr">{{ $okr['hid']['due'] ? 'محجوب' : ($o['o']->due ? substr((string) $o['o']->due, 0, 10) : '—') }}</bdi></span></div>
                        <p>@if ($o['overdue'])<span class="bdg bad">فات موعده</span>@endif
                            @if ($o['blocked'])<span class="bdg bad">متعثّر</span>@endif
                            @if ($o['stalled'])<span class="bdg wn">راكد</span>@endif</p>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>
@endif

{{-- ═══════════ ⑥ تبويبُ الاتّجاهات (§6.11 · §6.12) ═══════════ --}}
@if ($tab === 'trends')
    <section class="tc-plain">
        <h3>مسار درجة الجودة <small>لقطةٌ يومية — وبلا لقطتين لا اتّجاه</small></h3>
        @include('partials.cc.trend', ['series' => $qSeries, 'unit' => '٪',
            'empty' => 'لا لقطات بعد — تُكتب مع أتمتة الصباح، أو فوراً بـ hub:quality-snapshot'])
        @if ($history['delta'] !== null)
            <div class="sub" style="margin-top:8px">
                الفرقُ بين أوّل لقطةٍ وآخرها:
                <b>{{ $history['delta'] > 0 ? '▲ ' : ($history['delta'] < 0 ? '▼ ' : '') }}{{ abs($history['delta']) }}</b> نقطة
                @if ($history['fixed'] !== null) · أُغلق <b>{{ number_format($history['fixed']) }}</b> نقصاً @endif
            </div>
        @endif
    </section>

    {{-- اتّجاهُ الوحدات (WP-8.2 · §6.11 · §47) — «أيُّ الوحدات تتدهور؟ ما الذي
         تحسّن؟» **فرقٌ بين نقطتين** في سلسلة الوحدة نفسِها، لا ترتيبُ اليوم وحده.
         وبلا لقطتين لا وسم: «صفرُ تغيّر» جوابٌ كاذبٌ عن سؤالٍ لم يُقَس بعد. --}}
    @php
        $dqWorse  = collect($dqTrend)->where('dir', 'worsening')->take(10);
        $dqBetter = collect($dqTrend)->where('dir', 'improving')->sortBy('delta')->take(10);
        $dqYoung  = collect($dqTrend)->whereNull('dir')->count();
    @endphp
    <section class="tc-plain">
        <h3>اتّجاه الوحدات <small>بين أوّل لقطةٍ وآخرها</small></h3>
        @if (! $dqTrend)
            @include('partials.empty', ['icon' => '🕰️',
                'text' => 'لا لقطات بعد — الاتّجاه يظهر بعد لقطتين يوميّتين، ولا يُعرض صفرٌ مكان قياسٍ لم يقع'])
        @else
            @php $dvMax = max(1, collect($dqTrend)->max(fn ($m) => abs((int) $m['delta']))); @endphp
            @if ($dqWorse->isNotEmpty() || $dqBetter->isNotEmpty())
                {{-- ميزانٌ حول الصفر: إلى جهةٍ ما ازداد نقصُه وإلى الأخرى ما أُغلق منه --}}
                <div class="tc-sway">
                    @foreach ([['تدهورت', 'ازداد نقصُها', $dqWorse, 't-bad', '▲'], ['تحسّنت', 'أُغلق من نقصها', $dqBetter, 't-ok', '▼']] as [$hl, $hs, $set, $tn, $ar])
                        @continue ($set->isEmpty())
                        <div class="{{ $tn }}"><h4>{{ $hl }} <small>{{ $hs }}</small></h4>
                            @foreach ($set as $m)<a href="{{ route('m.index', $m['key']) }}" style="--w:{{ round(abs($m['delta']) * 100 / $dvMax) }}%"><span>{{ $m['label'] }}</span><b>{{ $ar }} {{ number_format(abs($m['delta'])) }}</b></a>@endforeach</div>
                    @endforeach
                </div>
            @else
                <p class="tc-none">لا وحدةَ تغيّر نقصُها بين اللقطتين — استقرارٌ لا تحسّن.</p>
            @endif
            @if ($dqYoung)<p class="sub">{{ $dqYoung }} وحدةً بلقطةٍ واحدة حتى الآن — اتّجاهها يظهر باللقطة الثانية.</p>@endif
        @endif
    </section>

    <section class="tc-plain">
        <h3>اتّجاه التنفيذ <small>لقطةٌ يومية لأربعة مقاييس — ونقطةٌ واحدة لا تصنع اتّجاهاً</small></h3>
        @php $exLbl = ['completion_pct' => 'الإنجاز٪', 'ontime_pct' => 'الالتزام٪',
                      'overdue' => 'المتأخّر', 'open_issues' => 'مشكلاتٌ مفتوحة']; $exUp = ['completion_pct', 'ontime_pct']; @endphp
        <ul class="tc-from">
            @foreach ($exHistory['metrics'] as $mk => $m)
                <li class="{{ ! $m['delta'] ? 't-g' : (($m['delta'] > 0) === in_array($mk, $exUp, true) ? 't-ok' : 't-bad') }}">
                    <h4>{{ $exLbl[$mk] ?? $mk }}</h4>
                    <p><span><small>أوّل لقطة</small>{{ $qcNum($m['first'], 1) }}</span><i aria-hidden="true"></i><span><small>آخر لقطة</small>{{ $qcNum($m['last'], 1) }}</span></p>
                    <small>@if ($m['delta'] === null) لا فرقَ يُقاس بعد @else الفرق <b class="ltr">{{ ($m['delta'] > 0 ? '+' : '') . $qcNum($m['delta'], 1) }}</b> @endif · {{ count($m['points']) }} نقطة</small>
                </li>
            @endforeach
        </ul>
    </section>
@endif

{{-- ═══════════ ⑦ تبويبُ المعالجة (§6.13) ═══════════ --}}
@if ($tab === 'actions')
    <p class="tc-say">كلُّ نتيجةٍ يفتح زرُّها مهمّةً واحدةً في نظام المهامّ — والنقرةُ الثانية تُعيدك إليها.
            @unless ($canRemediate)
                <br>⚠️ حسابُك لا يملك صلاحية <b>إضافة المهامّ</b> — النتائجُ تُقرأ ولا تُفتح لها مهمّة.
            @endunless
    </p>

    @php
        $qcRemediate = function (array $fields, string $title) use ($canRemediate) {
            if (! $canRemediate) return '';
            $h = '<form method="POST" action="' . e(route('remediation.store')) . '">'
                . csrf_field()->toHtml();
            foreach ($fields as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';

            return $h . '<button class="btn ghost xs" title="' . e($title) . '">🛠 مهمّة معالجة</button></form>';
        };
    @endphp

    @if (hub_is_owner())
        <section class="tc-queue">
            <h3>🧹 نتائج جودة البيانات</h3>
            <div class="sub">
                الأشدُّ أولاً — وأسماءُ السجلات لا تُعرض هنا: العيّنةُ في
                <a href="{{ route('quality.index', ['tab' => 'data']) }}">تبويب البيانات</a> وهو للمالك وحدَه.
            </div>
            @include('partials.cc.findings', [
                'empty' => 'لا نتائجَ جودة — لا شيءَ يُعالَج',
                'rows' => collect($actQuality)->map(fn ($c) => [
                    'sev' => $c['sev'] ?? null,
                    'title' => (hub_mod($c['module'])['label'] ?? $c['module']) . ' — ' . $c['label'],
                    'why' => $c['why'] ?? null,
                    'fix' => $c['fix'] ?? null,
                    'n' => $c['count'],
                    'url' => route('m.index', $c['module']) . '?qc=' . urlencode($c['key']),
                    'actions' => $qcRemediate(['kind' => 'quality', 'module' => $c['module'], 'rule' => $c['key']],
                        'تفتح مهمّةً واحدةً لهذه النتيجة'),
                ])->all(),
            ])
        </section>
    @endif

    {{-- الشدّةُ هنا **ترجمةُ حالةٍ معلومة لا درجةٌ محسوبة**: خارج الهدف ⇒ مرتفع،
         ولا يُقاس (فلترٌ ميّت) ⇒ متوسط — لأنّ الأول خللٌ في العمل والثاني خللٌ في
         القياس. لا وزنَ ولا جمعَ ولا رقمٌ يُخترَع من الانحراف. --}}
    <section class="tc-queue">
        <h3>📊 مؤشّرات خارج الهدف</h3>
        @include('partials.cc.findings', [
            'empty' => 'لا مؤشّر خارج هدفه — ولا فلترَ ميّت',
            'rows' => collect($actKpi)->map(fn ($k) => [
                'sev' => $k['health'] === 'dead' ? 'medium' : 'high',
                'title' => $k['name'],
                'why' => $k['explain'] . ($k['dead'] ? ' — ⚠️ فلترٌ لا يطابق السجل' : ''),
                'fix' => $k['owner'] ? 'المالك: ' . $k['owner'] : 'بلا مالكٍ معيَّن — عيّن مالكاً أولاً',
                'url' => route('kpis.index'),
                'actions' => $qcRemediate(['kind' => 'kpi', 'ref' => $k['id']], 'تفتح مهمّةً واحدةً لهذا المؤشّر'),
            ])->all(),
        ])
    </section>

    {{-- وكذلك هنا: علَمُ «فات موعدَه» أو «متعثّر» ⇒ مرتفع، و«راكد» وحدَه ⇒ متوسط
         (توقّفُ القياس ليس توقّفَ العمل). ترجمةُ علَمٍ لا درجةٌ مركّبة. --}}
    <section class="tc-queue">
        <h3>🎯 أهدافٌ عليها علَم</h3>
        @include('partials.cc.findings', [
            'empty' => $actOkrHid['status'] || $actOkrHid['pct'] ? 'أعلامُ الأهداف محجوبة عن دورك.' : 'لا هدفَ عليه علَم',
            'rows' => collect($actOkr)->map(fn ($o) => [
                'sev' => ($o['overdue'] || $o['blocked']) ? 'high' : 'medium',
                'title' => \App\Support\Platform\Modules\FieldMask::title('okrs', $o['o']),
                'why' => collect(['overdue' => 'فات موعدَه', 'blocked' => 'متعثّر', 'stalled' => 'راكد'])
                    ->filter(fn ($l, $k) => $o[$k])->values()->implode(' · ')
                    . ' · التقدّم ' . ($actOkrHid['pct'] ? 'محجوب' : ($o['pct'] === null ? 'غير مقيس' : $o['pct'] . '٪')),
                'fix' => $actOkrHid['owner'] ? 'المالك محجوب عن دورك' : ($o['owner'] ? 'المالك: ' . $o['owner'] : 'بلا مالكٍ معيَّن'),
                'url' => route('m.show', ['okrs', $o['o']->id]),
                'actions' => $qcRemediate(['kind' => 'okr', 'ref' => $o['o']->id], 'تفتح مهمّةً واحدةً لهذا الهدف'),
            ])->all(),
        ])
    </section>

    <section class="tc-queue">
        <h3>🎫 خروقات SLA</h3>
        <div class="sub">
            من طابور التذاكر المفتوحة (أقدمُ {{ \App\Http\Controllers\Web\QualityController::SLA_QUEUE_CAP }} تذكرة)
            بمحرّك <span class="mono ltr">hub_sla</span> نفسِه الذي تقرؤه @if (hub_can($qcU, 'tickets', 'v'))<a href="{{ route('support') }}">لوحة الدعم</a>@else<b>لوحة الدعم</b>@endif —
            لا عتبةَ ثانيةٌ تُكتب هنا.
        </div>
        @include('partials.cc.findings', [
            'empty' => $actSla === null ? 'خرقُ المهلة من أولوية التذكرة وحالتها، وأحدهما محجوب عن دورك.' : 'لا خرقَ SLA في الطابور المعروض',
            'rows' => collect($actSla)->map(fn ($s) => [
                'sev' => $s['sla']['resLate'] ? 'high' : 'medium',
                'title' => \App\Support\Platform\Modules\FieldMask::title('tickets', $s['t']) ?: $s['t']->id,
                'why' => collect(['respLate' => 'تأخّرُ الاستجابة', 'resLate' => 'تأخّرُ الحل'])
                    ->filter(fn ($l, $k) => $s['sla'][$k])->values()->implode(' · ')
                    . ' · السياسة ' . $s['sla']['policy'],
                'fix' => 'موعدُ الحل ' . $s['sla']['resDue']->format('Y-m-d H:i'),
                'url' => route('m.show', ['tickets', $s['t']->id]),
                'actions' => $qcRemediate(['kind' => 'sla', 'ref' => $s['t']->id], 'تفتح مهمّةً واحدةً لهذه التذكرة'),
            ])->all(),
        ])
    </section>
@endif
@endsection
