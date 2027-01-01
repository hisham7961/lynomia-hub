@extends('layouts.app')
@section('title', 'دفاتر الشركة')
@section('content')
@include('companybooks._head', ['title' => 'دفاتر الشركة', 'sub' => 'كما هي مرحّلةٌ في أودو: الربح، وما لنا وما علينا، والنقد'])
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner()
        ? 'لا شركةَ مفعَّلةٌ لدفاترها بعد. يلزم ربطُ شركةٍ من حساب أودو بشركتها هنا، ثم تفعيلُ «مبيعات أودو المستوردة» و«دفاتر أودو المستوردة» لها.'
        : 'لم تُفعَّل دفاترُ أيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@php
    $p = $a['profit']; $fig = $p['figures']; $was = $fig['previous'] ?? null;
    $abs = fn (?string $v) => \Brick\Math\BigDecimal::of($v ?? '0')->abs();
    $pct = fn (?string $v, \Brick\Math\BigDecimal $max) => $max->isZero() ? '0' : (string) $abs($v)->multipliedBy(100)->dividedBy($max, 2, \Brick\Math\RoundingMode::HalfUp);
    $big = fn (array $vs) => array_reduce($vs, fn ($m, $v) => $abs($v)->isGreaterThan($m) ? $abs($v) : $m, \Brick\Math\BigDecimal::zero());
    $line = fn (string $section) => collect($p['lines'])->firstWhere('key', 'total:' . $section)['open'] ?? null;
    $url = fn (?array $open) => \App\Support\Insights\Books\BooksScreen::linesUrl($f['company'], $open);
    $age = fn (string $side, array $x = []) => route('companybooks.aging', $keep + ['side' => $side] + $x);
    $on = fn (string $d) => new \Illuminate\Support\HtmlString('<bdi dir="ltr">' . e($d) . '</bdi>');
    $days = fn (array $d) => new \Illuminate\Support\HtmlString($d['from'] === $d['to'] ? $on($d['from']) : 'من ' . $on($d['from']) . ' إلى ' . $on($d['to']));
@endphp

{{-- ١: كم ربحنا ومقابل ماذا --}}
<section class="sl-change" aria-labelledby="dfr-h1">
@if ($fig)
    @php $loss = str_starts_with($fig['net'], '-'); $steps = array_filter([['income', '', 'إيراد الدفاتر'], $fig['cost_of_sales'] === null ? null : ['cost_of_sales', '−', 'تكلفة المبيعات'], ['expenses', '−', 'المصروفات'], ['net', '=', $loss ? 'الخسارة' : 'الربح']]);
        $max = $big(array_merge(...array_map(fn ($s) => [$fig[$s[0]], $was[$s[0]] ?? null], $steps))); @endphp
    <h3 id="dfr-h1">{{ $loss ? 'خسارةٌ في الدفاتر' : 'الربح في الدفاتر' }} <small class="dfr-when">{{ $days($p['period']) }}</small></h3>
    <p class="sl-fig"><a href="{{ route('companybooks.statement', ['kind' => 'profit'] + $keep) }}">@card($fig['net'], $cur)</a>
        @if ($was === null)<span class="nil">بلا مقارنة: {{ $p['comparison_reason'] }}</span>
        @else @include('partials.change', ['dir' => $fig['direction'], 'delta' => $money($fig['delta'], true), 'pct' => $fig['pct'] === null ? null : $money($fig['pct'], true)])@endif</p>
    <ol class="dfr-sum" aria-label="كيف صار الربح">
        @foreach ($steps as [$k, $sign, $name])
        <li class="{{ $k }} {{ str_starts_with($fig[$k], '-') ? 'neg' : '' }}">
            <b><span aria-hidden="true">{{ $sign }}</span> {{ $name }}</b>
            <span class="bar" aria-hidden="true"><i style="--w:{{ $pct($fig[$k], $max) }}%"></i>@if ($was)<u style="--w:{{ $pct($was[$k], $max) }}%"></u>@endif</span>
            <span class="now">@if ($k !== 'net' && $u = $url($line(['expenses' => 'operating_expenses'][$k] ?? $k)))<a href="{{ $u }}" title="السطور خلف هذا الرقم"><bdi dir="ltr">{{ $money($fig[$k]) }}</bdi></a>@else<bdi dir="ltr">{{ $money($fig[$k]) }}</bdi>@endif
                @if ($was)<small>كان <bdi dir="ltr">{{ $money($was[$k]) }}</bdi></small>@endif</span></li>
        @endforeach
    </ol>
    <p class="dfr-key">@if ($was)<span><i class="bar"></i> هذه الفترة</span><span><u></u> {{ \App\Support\Metrics\DateRange::MODES[$f['compare']] }}، {{ $days($p['comparison']) }}</span>@endif
        @if ($fig['gross'] === null)<span>{{ \App\Support\Metrics\Unavailable::text(\App\Support\Metrics\Unavailable::NO_COST) }}.</span>@endif</p>
@else
    <h3 id="dfr-h1">الربح في الدفاتر: غير متاح</h3><p class="sl-note bad">{{ $p['reason'] }}.</p>
@endif
@foreach ($p['gaps'] as $g)<p class="sl-note bad">{{ $g['text'] }}</p>@endforeach
@if ($p['notes'])<ul class="sl-notes">@foreach ($p['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
</section>

@foreach ($falls as $c)@include('partials.charts.walk', ['company' => $f['company']])@endforeach

{{-- ٢: كم لنا وكم علينا، ومنذ متى --}}
<div class="dfr-pair">
@foreach (['receivable' => ['لنا', 'من لنا عليه'], 'payable' => ['علينا', 'لمن علينا']] as $side => [$name, $who])
@php $s = $a[$side]; $max = $big(array_column([...$a['receivable']['buckets'], ...$a['payable']['buckets']], 'amount')); @endphp
<section class="sl-change" aria-labelledby="dfr-{{ $side }}">
    <h3 id="dfr-{{ $side }}">{{ $name }} <small class="dfr-when">في {{ $on($s['as_of']) }}</small></h3>
    @if ($s['state'] !== 'ok')<p class="sl-note bad">{{ $s['reason'] }}.</p>
    @else
    <p class="sl-fig"><a href="{{ $age($side) }}">@card($s['total'], $cur)</a></p>
    <ul class="dfr-age" aria-label="{{ $name }} بحسب التأخّر">
        @foreach ($s['buckets'] as $i => $x)
        <li class="{{ str_starts_with($x['amount'], '-') ? 'neg' : '' }}"><span>{{ $x['label'] }}</span><span class="bar b{{ $i }}" aria-hidden="true"><i style="--w:{{ $pct($x['amount'], $max) }}%"></i></span>
            @if ($x['documents'])<a href="{{ $age($side, ['bucket' => $x['key']]) }}"><bdi dir="ltr">{{ $money($x['amount']) }}</bdi></a>@else<bdi dir="ltr" class="nil">{{ $money($x['amount']) }}</bdi>@endif</li>
        @endforeach
    </ul>
    @if ($s['unapplied'] !== null && ! \Brick\Math\BigDecimal::of($s['unapplied'])->isZero())<p class="dfr-was">منها <bdi dir="ltr">{{ $money($s['unapplied']) }}</bdi> دفعاتٌ وإشعاراتٌ لم تُطابَق بفواتيرها بعد.</p>@endif
    @foreach ($s['gaps'] as $g)<p class="sl-note bad">{{ $g['text'] }}</p>@endforeach
    @if ($s['top'])
    <h4 class="dfr-h4">{{ $who }}</h4>
    <ol class="dfr-top">@foreach ($s['top'] as $t)<li><a href="{{ $age($side, ['party' => $t['key']]) }}">{{ $t['name'] }}</a><small>{{ $t['standing'] }}</small><bdi dir="ltr">{{ $money($t['total']) }}</bdi></li>@endforeach</ol>
    @if ($s['parties'] > count($s['top']))<a class="btn ghost sm" href="{{ $age($side) }}">كلُّ الأطراف ({{ number_format($s['parties']) }})</a>@endif
    @elseif (! $s['names'] && $s['documents'])<p class="dfr-key">أسماءُ الأطراف لا تظهر لحسابك. <a href="{{ $age($side) }}">افتح المستندات</a></p>
    @endif
    @endif
</section>
@endforeach
</div>

{{-- ٣: كم في الصندوق والبنوك دفتريّاً، وما قُبض --}}
@php $c = $a['cash']; $rc = $a['receipts']; @endphp
<div class="dfr-pair wide">
<section class="sl-change" aria-labelledby="dfr-cash">
    <h3 id="dfr-cash">النقد في الدفتر <small class="dfr-when">في {{ $on($c['as_of']) }}</small></h3>
    @if (! $books->cash)<p class="sl-fig"><span class="nil">محجوب</span></p><p class="dfr-was">رصيدُ البنوك لا يظهر لحسابك، ومعه الميزانيةُ وميزانُ المراجعة وحركةُ النقد: منها يُستخرج. يفتحه مديرُ الأدوار من وحدة «البنوك».</p>
    @elseif ($c['state'] !== 'ok')<p class="sl-note bad">{{ $c['reason'] }}.</p>
    @else
    <p class="sl-fig">@card($c['total'], $cur)</p>
    @if (count($c['weeks']) > 1)
    @php $max = $big(array_column($c['weeks'], 'amount')); $below = collect($c['weeks'])->contains(fn ($w) => str_starts_with($w['amount'], '-')); @endphp
    <div class="dfr-weeks {{ $below ? 'below' : '' }}" aria-hidden="true">@foreach ($c['weeks'] as $w)<span class="{{ str_starts_with($w['amount'], '-') ? 'neg' : '' }}" title="{{ $w['day'] }}: {{ $money($w['amount']) }}"><i style="--h:{{ $pct($w['amount'], $max) }}%"></i></span>@endforeach</div>
    <p class="dfr-ends" aria-hidden="true"><span>{{ $c['weeks'][0]['day'] }}</span><span>{{ end($c['weeks'])['day'] }}</span></p>
    @endif
    @if ($c['held'] !== null)<p class="dfr-was">المحجوز <bdi dir="ltr">{{ $money($c['held']) }}</bdi>، والمتاح <b><bdi dir="ltr">{{ $money($c['available']) }}</bdi></b></p>@endif
    <ul class="dfr-top">@foreach ($c['accounts'] as $x)<li><a href="{{ $url($x['open']) }}">{{ trim($x['code'] . ' ' . $x['name']) }}</a><bdi dir="ltr">{{ $money($x['amount']) }}</bdi></li>@endforeach</ul>
    <details class="sl-table"><summary>الرصيد آخرَ كلِّ أسبوع</summary><div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">نهاية يوم</th><th scope="col">الرصيد ({{ $cur }})</th></tr></thead>
        <tbody>@foreach (array_reverse($c['weeks']) as $w)<tr><th scope="row">{{ $on($w['day']) }}</th><td class="mono"><bdi dir="ltr">{{ $money($w['amount']) }}</bdi></td></tr>@endforeach</tbody></table></div></details>
    @include('companybooks._holds')
    @endif
</section>
<section class="sl-change" aria-labelledby="dfr-got">
    <h3 id="dfr-got">التحصيل من العملاء <small class="dfr-when">{{ $days($rc['period']) }}</small></h3>
    @if ($rc['current'] === null)<p class="sl-note bad">{{ $rc['reason'] }}.</p>
    @else
    <p class="sl-fig"><a href="{{ route('companybooks.receipts', $keep) }}">@card($rc['current'], $cur)</a></p>
    <p class="dfr-was">@if ($rc['previous'] === null)بلا مقارنة: {{ $rc['comparison_reason'] }}
        @else @include('partials.change', ['dir' => $rc['direction'], 'delta' => $money($rc['delta'], true), 'pct' => $rc['pct'] === null ? null : $money($rc['pct'], true)])، وكان <bdi dir="ltr">{{ $money($rc['previous']) }}</bdi> {{ $days($rc['comparison']) }}@endif</p>
    @if ($rc['notes'])<ul class="sl-notes">@foreach ($rc['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
    @endif
</section>
</div>

{{-- ٤: القوائم --}}
<nav class="dfr-books" aria-label="القوائم">@foreach (\App\Support\Insights\Books\BooksScreen::statements($books) as $k => [$n, $ask])<a href="{{ route('companybooks.statement', ['kind' => $k] + $keep) }}"><b>{{ $n }}</b><small>{{ $ask }}</small></a>@endforeach
    @if (\App\Support\Metrics\Books\Kinds\GivenKinds::on($f['company']))<a href="{{ route('companybooks.kinds', ['company' => $f['company']]) }}"><b>تصنيف الحسابات</b><small>فيمَ صُرف كلُّ حساب، وممَّ جاء</small></a>@endif
    @foreach (\App\Support\Insights\Books\Choices\ChoiceDesk::open(auth()->user()) as $of)@if (isset(\App\Support\Insights\Books\Choices\ChoiceDesk::companies(auth()->user(), $of)[$f['company']]))<a href="{{ route('companybooks.choices', ['of' => $of, 'company' => $f['company']]) }}"><b>{{ \App\Support\Insights\Books\Choices\ChoiceDesk::TITLES[$of] }}</b><small>{{ $of === 'tax' ? 'نوعُ كلِّ ضريبة، والمسجَّلُ بجانب نسبتها' : 'لتدخل قسمَها في حركة النقد' }}</small></a>@endif @endforeach
    @if (\App\Support\Platform\CompanyFeatures::on(\App\Support\Insights\Books\Audit\BooksAudit::FEATURE, $f['company']))<a href="{{ route('companybooks.audit', ['company' => $f['company']]) }}"><b>تدقيق الدفاتر</b><small>ما الذي لا يوافق بعضُه بعضاً</small></a>@endif
    @if (\App\Support\Platform\CompanyFeatures::on(\App\Support\Insights\Changes\ChangeCatalogue::FEATURE, $f['company']))<a href="{{ route('companychanges.index', ['company' => $f['company']]) }}"><b>ما تغيّر</b><small>هامشٌ ومصروفٌ ودفعاتٌ خرجت عن المعتاد</small></a>@endif</nav>

@include('companybooks._source', ['of' => [$p, $a['receivable'], $rc, $c]])
@endif
@endsection
