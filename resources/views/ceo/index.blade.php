@extends('layouts.app')
@section('title', 'لوحة CEO')
@section('content')
<div class="tk-top"><h2>ورقة القرار</h2><p>لوحة CEO، {{ now()->translatedFormat('l · j F Y') }}</p>
    <a class="btn ghost sm" href="{{ route('ceo', ['fresh' => 1]) }}">↻ تحديث</a>
    <button class="btn ghost sm" data-print>🖨 طباعة</button>
</div>

{{-- ═ الكيانُ المختار: ما يُصفّى يُصفّى، وما لا يُصفّى يُقال (الجولة ٣ · V7) ═
     أرقامُ هذه اللوحة الأساسية (المالية والمشاريع والعملاء والموظفون والمهام)
     تمرّ بـ`hub_company_scope` في المتحكّم. وهذه البطاقاتُ تُحسب في محرّكاتٍ
     عامّةٍ لا تعرف المبدّلَ — فتُوسَم بوسمها الظاهر لا بحاشيةٍ خفيّة. --}}
@php
    $gnTag = $activeCo
        ? '<span class="bdg wn" title="تُحسب على المنشأة كلِّها — لا تُصفّى على الكيان المختار">أرقام المجموعة</span>'
        : '';
@endphp
@include('partials._groupnums', ['gnCo' => $activeCo,
    'what' => 'بطاقاتُ طبقة القرار وصحّةُ الشركة والإيرادُ المتكرر',
    'parts' => 'حرج الآن · ينتظر قرارك · أين ينزف المال · تركّز الإيراد · المخاطر المفتوحة · تقرير صحة الشركة · الإيراد المتكرر (MRR/ARR)'])


{{-- ═ الحرجُ: كلُّ سببٍ مرّةً، وما قيل في قسمٍ أدناه لا يُعاد هنا ═ --}}
@if ($urgent['list'])
<section class="dz h-coral">
    <h3>حرج الآن {!! $gnTag !!}</h3>
    <ul class="dz-now">
        @foreach ($urgent['list'] as $m)
            <li><a href="{{ $m['url'] }}"><i aria-hidden="true">{{ $m['ico'] ?? '🔔' }}</i> {{ $m['title'] }}</a>
                <p>{{ $m['fix'] ?? $m['why'] }}</p>
                @include('partials._also', ['also' => $m['also']])</li>
        @endforeach
    </ul>
    @if ($urgent['more'])<p class="tk-hint">وفي <a href="{{ route('recs') }}">مركز التوصيات</a> من الحرج أيضاً: {{ $urgent['more'] }}.</p>@endif
</section>
@endif

{{-- ═ ① ما ينتظرني ═ --}}
@if (count($awaiting) || count($gov))
<section class="dz h-violet">
    <h3>ينتظر قرارك {!! $gnTag !!}</h3>
    <ol class="dz-ask">
        @foreach (array_merge($awaiting, $gov) as $a)
            <li><a class="{{ $a['tone'] === 'bad' ? 'bad' : '' }}" href="{{ $a['url'] }}">
                <b>{{ $a['n'] }}</b><span><strong>{{ $a['icon'] }} {{ $a['label'] }}</strong><small>{{ $a['why'] }}</small></span></a></li>
        @endforeach
    </ol>
</section>
@endif

{{-- ═ ② المال ═ --}}
<section class="dz h-azure">
    <h3>المال بالأرقام</h3>
    @if ($money['converted'])@include('partials._convertedcur', ['currency' => $currency, 'what' => 'أرقامُ المال أدناه'])
    @elseif ($money['mixed'])@include('partials._mixedcur', ['currency' => $currency, 'what' => 'أرقامُ المال أدناه', 'missing' => $money['missing']])@endif
    <div class="dz-money">
        <dl class="dz-net">
            <div class="big"><dt>صافي الشهر ({{ $currency }})</dt><dd class="{{ $kpi['netM'] >= 0 ? '' : 'txt-bad' }}"><a href="{{ route('reports.finance') }}">{{ number_format($kpi['netM'], 0) }}</a></dd></div>
            <div><dt>صافي السنة</dt><dd class="{{ $kpi['netY'] >= 0 ? '' : 'txt-bad' }}"><a href="{{ route('reports.finance') }}">{{ number_format($kpi['netY'], 0) }}</a></dd></div>
            <div class="owe"><dd><a href="{{ route('reports.finance') }}"><b>{{ number_format($kpi['unpaid'], 0) }}</b><span>مستحقات لم تُحصَّل</span></a></dd></div>
        </dl>
        <div class="dz-chart">
            @include('lds.chart', ['type' => 'bar', 'title' => 'دخل مقابل مصروف — ٦ أشهر', 'labels' => collect($months)->pluck('l')->all(),
                'series' => [['name' => 'دخل', 'data' => collect($months)->pluck('i')->all()], ['name' => 'مصروف', 'data' => collect($months)->pluck('e')->all()]]])
        </div>
    </div>
    @if ($trend)
        <p class="dz-say {{ $trend['delta'] >= 0 ? 'up' : 'down' }}"><b><a href="{{ route('reports.finance') }}">{{ $trend['delta'] >= 0 ? '+' : '−' }}{{ number_format(abs($trend['delta']), 0) }} {{ $currency }}</a></b> {{ $trend['verdict'] }}
            @if ($trend['vsBase'] !== null)<span>ومقارنةً بمتوسط {{ $trend['sameDays'] ? 'الأيام نفسها من ' : '' }}الأشهر السابقة: <b class="{{ $trend['vsBase'] >= 0 ? '' : 'txt-bad' }}">{{ $trend['vsBase'] >= 0 ? '+' : '−' }}{{ number_format(abs($trend['vsBase']), 0) }}</b></span>@endif</p>
    @endif

    @if (count($leaks))
        @php $lkTop = collect($leaks)->groupBy('cur')->map(fn ($g) => max(1, $g->max('amount'))); @endphp
        <h4>أين ينزف المال {!! $gnTag !!}</h4>
        <ul class="dz-leak">
            @foreach ($leaks as $l)
                <li style="--w:{{ max(2, round($l['amount'] / $lkTop[$l['cur']] * 100)) }}%" class="{{ $l['tone'] === 'bad' ? 'bad' : '' }}">
                    <a href="{{ $l['url'] }}"><span>{{ $l['icon'] }} {{ $l['label'] }}</span>
                        <b>{{ number_format($l['amount'], 0) }} <small>{{ $l['cur'] }}</small>@if ($l['mixed'] ?? false)<span title="جُمعت مبالغُ بعملاتٍ مختلفة في رقمٍ واحد — لا محرّك تحويل في النظام، فاقرأه مؤشّراً لا رقماً دقيقاً">⚠</span>@endif</b></a>
                    <small>{{ $l['why'] }}</small></li>
            @endforeach
        </ul>
    @endif

    <h4>أعلى المستحقات غير المحصلة</h4>
    <ul class="dz-owe">
        @forelse ($unpaidTop as $u)
            <li><a href="{{ route('m.show', ['fin', $u->id]) }}">{{ $u->no ?: \Illuminate\Support\Str::limit($u->partner, 20) }}</a>
                <small>{{ \Illuminate\Support\Str::limit($u->partner, 24) }}{{ $u->due ? ' · استحق ' . substr($u->due, 0, 10) : '' }}</small>
                <b>{{ number_format($u->total - $u->paid, 0) }}@if (filled($u->currency) && ! \App\Support\Finance\Currency::same($u->currency, $currency)) <small>{{ $u->currency }}</small>@endif</b><span class="bdg {{ hub_tone($u->state) }}">{{ $u->state }}</span></li>
        @empty
            <li class="tk-hint">كل المستحقات محصلة 🎉</li>
        @endforelse
    </ul>
</section>

{{-- ═ ③ الإيراد: من أين يأتي وما القادم ═ --}}
<section class="dz h-teal">
    <h3>الإيراد</h3>
    {{-- من السجلِّ الذي تقرؤه شاشةُ «مبيعات الشركة»، فالرقمُ هنا هو رقمُها. وكلُّ شركةٍ وحدَها: لا تُجمع عملتان --}}
    @if ($sales['rows'])
        <h4>المبيعات في أودو، {{ $sales['period'] }}</h4>
        <ul class="dz-sales">
            @foreach ($sales['rows'] as $co)
                {{-- ما يقال عن الرقمين معاً يقال مرّةً تحتهما --}}
                @php $both = array_values(array_intersect(...array_column($co['cards'], 'notes'))); @endphp
                <li><h5>{{ $co['name'] }}</h5>
                @foreach ($co['cards'] as $c)
                    @php $top = max(0.0, (float) $c['current'], (float) $c['previous']); $unit = $c['currency'] === null ? null : \App\Support\Money\CurrencyCode::label($c['currency']); @endphp
                    <a href="{{ $c['source_link'] }}">
                        <span>{{ $c['label'] }}</span>
                        <b>@card($c['current'], $unit, $c['reason'])</b>
                        @if ($c['state'] === 'ok')
                            @if ($top > 0)<span class="pair" aria-hidden="true">@foreach (['current', 'previous'] as $k)<i style="--w:{{ max(0, round((float) $c[$k] / $top * 100, 1)) }}%"></i>@endforeach</span>@endif
                            <small>@if ($c['pct'] !== null)@include('partials.change', ['dir' => $c['direction'], 'pct' => $c['pct'], 'good' => 'up'])@endif
                                {{ $sales['before'] }}: @money($c['previous'], $unit)</small>
                        @elseif ($c['current'] !== null)
                            <small>{{ $c['reason'] }}</small>
                        @endif
                        @foreach (array_diff($c['notes'], $both) as $n)<small>{{ $n }}</small>@endforeach
                    </a>
                @endforeach
                @foreach ($both as $n)<p>{{ $n }}</p>@endforeach</li>
            @endforeach
        </ul>
        @if ($weeks && ! $weeks['sets'])<p class="tk-hint">بلا أيّامٍ معروفةٍ بعد: {{ implode('، ', $weeks['silent']) }}.</p>@elseif ($weeks)@include('partials.charts.side', ['c' => $weeks, 'question' => 'أيُّ شركةٍ تصعد وأيُّها تهبط؟ المبيعات المؤكّدة أسبوعاً أسبوعاً', 'url' => fn (string $co) => route('companysales.index', ['company' => $co])])@endif
        @if ($sales['more'])<p class="tk-hint">وفي <a href="{{ route('companysales.index') }}">مبيعات الشركة</a> أيضاً: {{ \App\Support\Platform\Counted::of($sales['more'], 'company') }}.</p>@endif
    @endif
    @if ($conc)
        <h4>تركّز الإيراد <span class="bdg {{ $conc['tone'] }}">{{ $conc['firstPct'] }}٪</span> {!! $gnTag !!}</h4>
        <p class="tk-hint">{{ $conc['verdict'] }}
            {{-- **النسبةُ على مقامٍ موحَّد**: حين تُحوَّل الفواتيرُ بأسعارِ الصرف
                 يصير «٤٠٪» رقماً لا مؤشّراً — ويُقال ذلك بدل أن يُفترَض (v2.542) --}}
            @if ($conc['converted'] ?? false)<span class="dz-ok">✓ محوَّلٌ إلى {{ $conc['cur'] }} بأسعارِ الصرف المسجَّلة.</span>@endif</p>
        {{-- شريطٌ واحدٌ هو الإيرادُ كلُّه: كلُّ عميلٍ بقدر حصّته، والباقي مُخطَّط --}}
        <div class="dz-share" aria-hidden="true">@foreach ($conc['top'] as $c)<i style="--w:{{ min(100, $c['pct']) }}%"></i>@endforeach</div>
        <ol class="dz-top">@foreach ($conc['top'] as $c)<li>@if ($c['id'] !== null)<a href="{{ route('m.show', ['clients', $c['id']]) }}">{{ $c['name'] }}</a>@else<span>{{ $c['name'] }}</span>@endif<b>{{ $c['pct'] }}٪</b><small>{{ number_format($c['amount'], 0) }}</small></li>@endforeach</ol>
        <p class="tk-hint">أكبر ثلاثة عملاء يشكّلون <b>{{ $conc['top3Pct'] }}٪</b> من إيراد اثني عشر شهراً — من أصل {{ $conc['n'] }} عميلاً دافعاً.</p>
    @endif
    {{-- `hub_mrr` يحسب الاختلاط ويسلّمه للواجهة؛ وكان العرضُ يُسقط صدقَه ويطبع رقماً واحداً --}}
@if ($mrr['converted'] ?? false)
    @include('partials._convertedcur', ['currency' => $mrr['currency'] ?? setting('app.currency', 'د.ك'),
        'what' => 'الإيرادُ المتكرر (MRR/ARR) أدناه'])
@endif
@if ($mrr['mixed'] ?? false)
    @include('partials._mixedcur', ['currency' => $mrr['currency'] ?? setting('app.currency', 'د.ك'),
        'what' => 'الإيرادُ المتكرر (MRR/ARR) أدناه', 'missing' => $mrr['missing'] ?? []])
    <div class="dz-cur">
        <div class="tblwrap"><table class="tbl">
            <thead><tr><th>العملة</th><th>MRR</th><th>ARR</th><th>عقود</th></tr></thead>
            <tbody>
            @foreach ($mrr['byCurrency'] ?? [] as $bc)
                <tr><td>{{ $bc['currency'] }}</td>
                    <td class="mono">{{ number_format($bc['mrr'], 2) }}</td>
                    <td class="mono">{{ number_format($bc['arr'], 2) }}</td>
                    <td class="mono sub">{{ $bc['contracts'] }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </div>
@endif
    <dl class="dz-row">
        <div><dt>MRR — إيراد شهري متكرر{{ ($mrr['mixed'] ?? false) ? '' : ' (' . ($mrr['byCurrency'][0]['currency'] ?? setting('app.currency', 'د.ك')) . ')' }} {!! $gnTag !!}</dt><dd><a href="{{ route('sales.dashboard') }}">{{ number_format($mrr['mrr'], 0) }}</a></dd></div>
        <div><dt>مسار المبيعات المفتوح</dt><dd><a href="{{ route('sales.dashboard') }}">{{ number_format($pipe['pipeline'], 0) }}</a></dd></div>
        <div><dt>المرجّح باحتمال الإغلاق</dt><dd><a href="{{ route('sales.dashboard') }}">{{ number_format($pipe['weighted'], 0) }}</a></dd></div>
        @if ($pipe['winRate'] !== null)
            <div><dt>نسبة الفوز من المحسوم</dt><dd class="{{ $pipe['winRate'] < 40 ? 'txt-bad' : '' }}"><a href="{{ route('sales.dashboard') }}">{{ $pipe['winRate'] }}٪</a></dd></div>
        @endif
    </dl>
    @if ($pipe['lostReasons'] || $pipe['lostToCompetitors'])
        <div class="dz-two">
        @if ($pipe['lostReasons'])
            @php $lostWords = (array) (collect(hub_mod('clients')['fields'])->firstWhere('key', 'lostReason')['options'] ?? []); @endphp
            <div><h4>لماذا نخسر</h4><ul class="dz-lost">
                @foreach (array_slice($pipe['lostReasons'], 0, 6) as $l)<li><a href="{{ $l['reason'] !== 'غير مسجَّل' && ! in_array($l['reason'], $lostWords, true) ? route('sales.dashboard') : route('m.index', ['clients', 'status' => 'خسارة', 'fl' => [$l['reason'] === 'غير مسجَّل' ? ['f' => 'lostReason', 'o' => 'empty'] : ['f' => 'lostReason', 'o' => 'eq', 'v' => $l['reason']]]]) }}">{{ $l['reason'] }}</a><small>{{ $l['count'] }}</small><b>{{ number_format($l['value'], 0) }}</b></li>@endforeach
            </ul></div>
        @endif
        @if ($pipe['lostToCompetitors'])
            <div><h4>خسرنا لصالح</h4><ul class="dz-lost">
                @foreach (array_slice($pipe['lostToCompetitors'], 0, 6) as $c)<li><a href="{{ route('m.show', ['competitors', $c['id']]) }}">{{ $c['name'] }}</a><small>{{ $c['count'] }}</small><b>{{ number_format($c['value'], 0) }}</b></li>@endforeach
            </ul></div>
        @endif
        </div>
    @endif
</section>

{{-- ═ ④ الخطر والصحة ═ --}}
<section class="dz h-coral">
    <h3>الخطر والصحة</h3>
    @if (count($risks))
        <h4>مخاطر مفتوحة {!! $gnTag !!}</h4>
        <ul class="dz-risk">
            @foreach ($risks as $r)
                <li><a href="{{ route('m.show', [$r['module'], $r['id']]) }}">{{ $r['icon'] }} {{ \Illuminate\Support\Str::limit($r['title'], 60) }}</a>
                    <span class="bdg {{ $r['tone'] }}">{{ $r['sev'] }}</span>
                    <small>{{ $r['status'] }}@if ($r['age'] !== null)، مفتوحة منذ {{ $r['age'] }} يوماً@endif</small></li>
            @endforeach
        </ul>
    @endif
    <h4>تقرير صحة الشركة {!! $gnTag !!}</h4>
    @if (count($health))
        <div class="dz-health">
            @foreach ($health as $sec => $h)
                {{-- **بُعدٌ بلا بياناتٍ يُعلَن «لا بيانات» لا «١٠٠٪»** (مجلس الخبراء · PROD-10):
                     «الصفرُ من صفر» يعني «لم يُقَس» لا «ممتاز»، ودرجتُه تعود فورَ وجودِ أوّلِ سجلّ. --}}
                @php $ms = (bool) ($h['measured'] ?? true); @endphp
                <a href="{{ route(...\App\Support\Insights\CompanyHealth::OPENS[$sec]) }}" class="{{ ! $ms ? 'none' : ($h['score'] >= 75 ? 'h-teal' : ($h['score'] >= 50 ? 'h-amber' : 'h-coral')) }}">
                    <i style="--w:{{ $ms ? $h['score'] : 0 }}%"></i>
                    @if ($ms)<b>{{ $h['score'] }}٪</b>@else<b title="لا سجلّاتٍ في هذا البُعد — لا يُقاس بعد">—</b>@endif
                    <span>{{ $sec }}</span><small>{{ $ms ? $h['note'] : 'لا سجلّاتٍ بعد — لا يُقاس' }}</small>
                </a>
            @endforeach
        </div>
    @else
        <p class="tk-hint">لا بيانات كافية بعد لحساب المؤشرات</p>
    @endif
</section>

{{-- ═ ⑤ العمل والناس ═ --}}
<section class="dz h-aqua">
    <h3>العمل والناس</h3>
    <dl class="dz-row">
        <div><dt>مشاريع جارية</dt><dd><a href="{{ route('m.index', ['projects', 'open' => 1]) }}">{{ $kpi['projects'] }}</a></dd></div>
        <div><dt>مهام مفتوحة</dt><dd><a href="{{ route('m.index', ['tasks', 'open' => 1]) }}">{{ $kpi['openTasks'] }}</a></dd></div>
        <div><dt>مهام متأخرة</dt><dd class="{{ $kpi['lateTasks'] ? 'txt-bad' : '' }}"><a href="{{ route('m.index', ['tasks', 'open' => 1, 'late' => 1]) }}">{{ $kpi['lateTasks'] }}</a></dd></div>
        <div><dt>عملاء</dt><dd><a href="{{ route('m.index', 'clients') }}">{{ $kpi['clients'] }}</a></dd></div>
        <div><dt>موظفون</dt><dd><a href="{{ route('m.index', 'hr') }}">{{ $kpi['emps'] }}</a></dd></div>
    </dl>
    <div class="dz-two">
        <div><h4>تقدم المشاريع الجارية</h4>
            <ul class="dz-run">
            @forelse ($projects as $p)
                <li style="--w:{{ (int) ($p->progress ?? 0) }}%"><a href="{{ route('m.show', ['projects', $p->id]) }}">{{ \Illuminate\Support\Str::limit($p->name, 34) }}</a><b>{{ $p->progress !== null ? $p->progress . '٪' : '—' }}</b></li>
            @empty
                <li class="tk-hint">لا مشاريع جارية</li>
            @endforelse
            </ul>
        </div>
        <div><h4>المهام بالحالة</h4>
            @include('partials.chart_donut', ['slices' => $taskSlices])
        </div>
    </div>
    {{-- الفريق اليوم — يقرأ «نداءَ اليوم» نفسَه (الجولة ١ · F9): الحاضرُ من ختم فعلاً،
         والغائبُ بالفرق، ولا يُعلَن «مكتمل» فوق صفرِ بيانات --}}
    <h4><a href="{{ route('workforce.team') }}">الفريق اليوم</a> <span class="bdg g">{{ $teamRoll['n']['in'] }} حاضر</span>
        @if ($teamRoll['n']['late'])<span class="bdg wn">{{ $teamRoll['n']['late'] }} متأخر</span>@endif
        @if ($teamRoll['n']['absent'])<span class="bdg bad">{{ $teamRoll['n']['absent'] }} غائب</span>@endif
        @if ($teamRoll['n']['noreport'])<span class="bdg wn">{{ $teamRoll['n']['noreport'] }} بلا تقرير</span>@endif
    </h4>
    <table class="mini">
            {{-- `kind` يميّز إجازةَ الخصمِ من العذرِ المأذون (الخاتمة · X1): كلاهما
                 «ليس على رأسِ عملِه اليوم»، وخلطُهما كان يجعل «سلفةً» معتمدةً إجازةً --}}
            @foreach ($onLeave as $l)
                <tr><td>{{ $l->name }}<div class="sub">{{ $l->type }}@if ($l->to) · يعود {{ substr((string) $l->to, 0, 10) }}@endif</div></td>
                    <td class="acts"><span class="bdg {{ $l->kind === 'leave' ? 'wn' : 'ac' }}">{{ $l->kind === 'leave' ? 'إجازة' : 'مأذون' }}</span></td></tr>
            @endforeach
            @if ($teamRoll['n']['absent'])
                <tr><td>{{ \Illuminate\Support\Str::limit(implode('، ', array_column($teamRoll['buckets']['absent'], 'name')), 60) }}
                        <div class="sub">بلا ختمِ حضورٍ ولا إجازةٍ معتمدة</div></td>
                    <td class="acts"><span class="bdg bad">غائب</span></td></tr>
            @endif
            @if ($teamRoll['weekend'] && ! $teamRoll['any_stamp'] && $onLeave->isEmpty())
                <tr><td class="sub">اليوم عطلة أسبوعية</td></tr>
            @elseif (! $teamRoll['any_stamp'] && $onLeave->isEmpty())
                <tr><td class="sub">لا بيانات حضور بعد — لم يُسجَّل أيُّ ختمٍ اليوم.
                        <a href="{{ route('workforce.team') }}">نداء اليوم ↗</a></td></tr>
            @elseif ($onLeave->isEmpty() && ! $teamRoll['n']['absent'])
                <tr><td class="sub">الجميع حاضرون — لا غيابَ ولا إجازة اليوم ✅</td></tr>
            @endif
    </table>
</section>
@endsection
