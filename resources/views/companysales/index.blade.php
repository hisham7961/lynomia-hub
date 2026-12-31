@extends('layouts.app')
@section('title', 'مبيعات الشركة')
@section('content')
@php
    $q = fn (array $x = []) => route('companysales.index', array_filter($x + ['company' => $f['company'], 'metric' => $f['metric'], 'period' => $f['period'], 'compare' => $f['compare'], 'by' => $f['by']]
        + ['within' => $within['key'] ?? null] + ($f['period'] === 'custom' ? ['from' => $f['from'], 'to' => $f['to'], 'span' => $f['span']] : [])));
    $ev = fn (array $p, ?string $group = null) => route('companysales.evidence', array_filter(['company' => $f['company'], 'metric' => $f['metric'], 'from' => $p['from'], 'to' => $p['to'], 'by' => $group ? $f['by'] : null, 'group' => $group, 'within' => $within['key'] ?? null,
        'view' => http_build_query(\Illuminate\Support\Arr::only($f, $f['period'] === 'custom' ? ['period', 'from', 'to', 'span', 'compare', 'by', 'within'] : ['period', 'compare', 'by', 'within']))]));
    $days = fn (array $p) => $p['from'] === $p['to'] ? $p['from'] : 'من ' . $p['from'] . ' إلى ' . $p['to'];
@endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">🧾</span><div><h2>مبيعات الشركة</h2><p>من نظام المحاسبة المربوط، مقابل فترةٍ مماثلة</p></div>
</div>

@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner()
        ? 'لا شركةَ مفعَّلةٌ لأرقام المبيعات بعد. يلزم ربطُ شركةٍ من حساب أودو بشركتها هنا، ثم تفعيلُ القدرة لها.'
        : 'لم تُفعَّل أرقامُ المبيعات لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
<form method="GET" action="{{ route('companysales.index') }}" class="sl-ask" aria-label="اختيار الرقم والفترة">
    <input type="hidden" name="metric" value="{{ $f['metric'] }}"><input type="hidden" name="by" value="{{ $f['by'] }}">@if ($within)<input type="hidden" name="within" value="{{ $within['key'] }}">@endif
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $f['company'])>{{ $n }}</option>@endforeach</select></label>
    <label>الفترة <select class="inp" name="period" data-submit-on-change>@foreach (\App\Support\Insights\Sales\SalesScreen::PERIODS as $k => $n)<option value="{{ $k }}" @selected($k === $f['period'])>{{ $n }}</option>@endforeach</select></label>
    @if ($f['period'] === 'custom')
        <label>من <input class="inp" type="date" name="from" value="{{ $f['from'] }}" required></label>
        <label>إلى <input class="inp" type="date" name="to" value="{{ $f['to'] }}" required></label>
    @endif
    <label>مقابل <select class="inp" name="compare" data-submit-on-change>@foreach (\App\Support\Metrics\DateRange::MODES as $k => $n)<option value="{{ $k }}" @selected($k === $f['compare'])>{{ $n }}</option>@endforeach</select></label>
    <button class="btn">عرض الأرقام</button>
</form>
@if ($bad)<p class="sl-note bad" role="alert">تعذّرت قراءةُ الفترة: {{ $bad }}. المعروضُ الشهرُ حتى أمس؛ صحّح التاريخين وأعِد العرض.</p>@endif

@if ($within)<p class="sl-note">المعروض قناة «{{ $within['name'] }}» وحدها. <a href="{{ $q(['within' => null, 'by' => 'channel']) }}">كل القنوات</a></p>@else
<nav class="tabs" aria-label="أيُّ مبيعات">
    @foreach (\App\Support\Metrics\MetricRegistry::all() as $k => $m)<a class="tab {{ $k === $f['metric'] ? 'on' : '' }}" @if ($k === $f['metric']) aria-current="true" @endif href="{{ $q(['metric' => $k]) }}">{{ $m->label }}</a>@endforeach
</nav>
@endif

{{-- ١: ما الذي تغيّر --}}
<section class="sl-change" aria-labelledby="sl-h1">
@if ($a['state'] === 'ok')
    <h3 id="sl-h1">@switch($a['direction'])
        @case('up'){{ $def->label }} زادت @break
        @case('down'){{ $def->label }} نقصت @break
        @default{{ $def->label }} لم تتغيّر @endswitch</h3>
    <p class="sl-fig"><bdi dir="ltr">{{ $money($a['delta'], true) }}</bdi> <small>{{ $cur }}</small>
        @if ($a['pct'] !== null)@include('partials.change', ['dir' => $a['direction'], 'pct' => $money($a['pct'], true)])
        @else<span class="nil">بلا نسبة: {{ $a['pct_reason']['text'] }}</span>@endif</p>
@else
    <h3 id="sl-h1">{{ $def->label }}: {{ $a['current'] === null ? 'غير متاحة' : 'لا مقارنة' }}</h3>
    <p class="sl-note bad">{{ $a['reason'] }}.</p>
@endif
@if ($a['current'] !== null)
    <dl class="sl-two">
        @foreach ([['current', 'period', 'هذه الفترة'], ['previous', 'comparison', \App\Support\Metrics\DateRange::MODES[$f['compare']]]] as [$k, $p, $name])
        <div class="{{ $k }}"><dt>{{ $name }} <small>{{ $days($a[$p]) }}، {{ \App\Support\Metrics\DateRange::daysInWords($a[$p]['days']) }}</small></dt>
            <dd>@if ($a[$k] === null)<span class="nil">غير معلوم</span>@else<span aria-hidden="true"><i style="--w:{{ $bars[$k] }}%"></i></span>
                <a href="{{ $ev($a[$p]) }}" title="المستندات خلف هذا الرقم"><bdi dir="ltr">{{ $money($a[$k]) }}</bdi> <small>{{ $cur }}</small></a>@endif</dd></div>
        @endforeach
    </dl>
@endif
@if ($a['notes'])<ul class="sl-notes">@foreach ($a['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
</section>

@if ($stores !== null)
{{-- وبجانبه ما طُلب في المتاجر للأيّام نفسها: كلمةٌ أخرى عن البيع نفسه --}}
<section class="sl-src" aria-labelledby="sl-h4"><h3 id="sl-h4">المطلوب في المتاجر للأيام نفسها</h3>
    <dl><div><dt>المطلوب</dt><dd>@if ($stores['state'] !== 'told'){{ $stores['why'] }}. @elseif (! $stores['amounts']){{ $stores['missing'] || $stores['unsure'] ? 'غير معلوم: لا طلب فيما قُرئ من هذه الأيام.' : 'لا طلبات في هذه الأيام.' }} @else @foreach ($stores['amounts'] as $x)<b><bdi>{{ $x['text'] }}</bdi></b>@if (! $loop->last)، @endif @endforeach <small>{{ \App\Support\Platform\Counted::of($stores['orders'], 'order') }}</small>@if ($stores['asked'] > 0) <small>ينتظر {{ \App\Support\Platform\Counted::of($stores['asked'], 'order') }} منها جواباً عن ربطه، فقد يكون بيع معدوداً مرتين.</small>@endif @endif
            <a href="{{ route('storesales.index', ['company' => $f['company'], 'period' => 'custom', 'from' => $a['period']['from'], 'to' => $a['period']['to']]) }}">ما قاله كل متجر</a></dd></div>
        @if ($stores['missing'])<div><dt>ينقصه</dt><dd>{{ $stores['lacks'] }}@if ($stores['amounts'])، فالرقم أقل مما طُلب@endif.</dd></div>@endif
        @if ($stores['unsure'])<div><dt>لا يُعرف</dt><dd>إلى أين قُرئ {{ implode('، و', $stores['unsure']) }}، فقد يكون طُلب أكثر.</dd></div>@endif
        <div><dt>لا يُجمع</dt><dd>طلب المتجر ومستنده في أودو بيع واحد في وقتين. لا يُجمع هذا مع «{{ $def->label }}».</dd></div></dl>
</section>
@endif

{{-- ٢: ما الذي صنع الفرق --}}
@if ($a['state'] === 'ok')
<section class="sl-why" aria-labelledby="sl-h2">
    <header><h3 id="sl-h2">ما الذي صنع الفرق</h3>
        @if (count($dims) > 1)<nav aria-label="التفصيل حسب">@foreach ($dims as $d)<a class="tab {{ $d === $f['by'] ? 'on' : '' }}" @if ($d === $f['by']) aria-current="true" @endif href="{{ $q(['by' => $d]) }}">{{ \App\Support\Metrics\SalesQuestion::BY[$d] }}</a>@endforeach</nav>@endif</header>
    @if ($f['by'] === 'product')<p class="sub"><a href="{{ route('companysales.classes', ['company' => $f['company']]) }}">أيُّ الأصناف يصنع المبيعات (تصنيف أ ب ج)</a>@if ($stock)، و<a href="{{ route('companystock.index', ['company' => $f['company']]) }}">ماذا سينفد منها ومتى</a>@endif</p>
    @elseif ($f['by'] === 'customer')<p class="sub">الفروعُ محسوبةٌ لعميلها التجاريّ. <a href="{{ route('companycustomers.index', ['company' => $f['company']]) }}">من عملاؤنا ومن توقّف منهم</a></p>@endif
    @if (! $a['groups'])
        @include('partials.empty', ['text' => 'لا مبيعاتَ في الفترتين. هذا صفرٌ مقروءٌ من المصدر، لا بياناتٌ ناقصة.'])
    @else
    <p class="sub">الأكبرُ أثراً أوّلاً، والبقيّةُ مجموعةً في الآخر. إلى جهةٍ ما زاد، وإلى الأخرى ما نقص، والمقياسُ واحد.</p>
    <ol class="sl-bars">
        @foreach ($a['groups'] as $i => $g)
        @php $dn = str_starts_with($g['delta'], '-'); $open = in_array($g['kind'], ['group', 'none'], true); @endphp
        <li class="{{ $dn ? 'dn' : 'up' }} {{ $g['kind'] }}">
            <div class="who"><b>@if ($f['by'] === 'channel' && $open)<a href="{{ $q(['within' => $g['key'], 'by' => 'product']) }}" title="ما بيع من هذه القناة">{{ $g['label'] }}</a>@else{{ $g['label'] }}@endif</b>
                <small>@if ($stock && $g['kind'] === 'group')<a href="{{ route('companystock.item', ['company' => $f['company'], 'item' => $g['key']]) }}">مخزونُه</a>، @endif @if ($g['present_in'] === 'previous')<em>توقّف</em> @elseif ($g['present_in'] === 'current')<em>جديدٌ في هذه الفترة</em> @endif
                    @if ($open && $g['present_in'] !== 'current')<a href="{{ $ev($a['comparison'], $g['key']) }}" title="مستندات فترة المقارنة"><bdi dir="ltr">{{ $money($g['previous']) }}</bdi></a>@else<bdi dir="ltr">{{ $money($g['previous']) }}</bdi>@endif
                    <span class="vh">صارت</span><i class="to" aria-hidden="true">←</i>
                    @if ($open && $g['present_in'] !== 'previous')<a href="{{ $ev($a['period'], $g['key']) }}" title="مستندات هذه الفترة"><bdi dir="ltr">{{ $money($g['current']) }}</bdi></a>@else<bdi dir="ltr">{{ $money($g['current']) }}</bdi>@endif</small></div>
            <div class="track" aria-hidden="true"><i style="--w:{{ $bars['groups'][$i] }}%"></i></div>
            <div class="val"><bdi dir="ltr">{{ $money($g['delta'], true) }}</bdi></div>
        </li>
        @endforeach
    </ol>
    <details class="sl-table"><summary>الأرقام جدولاً، مع حصّة كلِّ سطرٍ من الفرق</summary>
        <div class="tblwrap"><table class="tbl"><caption class="vh">{{ $def->label }} حسب {{ \App\Support\Metrics\SalesQuestion::BY[$f['by']] }} بـ{{ $cur }}</caption>
            <thead><tr><th scope="col">{{ \App\Support\Metrics\SalesQuestion::BY[$f['by']] }}</th><th scope="col">هذه الفترة</th><th scope="col">فترة المقارنة</th><th scope="col">الفرق ({{ $cur }})</th><th scope="col">الحصّة من الفرق</th></tr></thead>
            <tbody>@foreach ($a['groups'] as $g)<tr><th scope="row">{{ $g['label'] }}</th><td class="mono"><bdi dir="ltr">{{ $money($g['current']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($g['previous']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($g['delta'], true) }}</bdi></td><td class="mono">@if ($g['share'] !== null)<bdi dir="ltr">{{ $money($g['share']) }}%</bdi>@else — @endif</td></tr>@endforeach</tbody>
            <tfoot><tr><th scope="row">المجموع</th><td class="mono"><bdi dir="ltr">{{ $money($a['current']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($a['previous']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($a['delta'], true) }}</bdi></td><td></td></tr></tfoot>
        </table></div>
        <p class="sub">حصّةٌ سالبةٌ تعني أن السطرَ تحرّك بعكس الفرق الكلّيّ، وقد تتجاوز حصّةٌ مئةً حين يعوّضها غيرُها.</p></details>
    @endif
</section>
@endif

{{-- ٣: في أيِّ يومٍ نبيع --}}
@if ($byDay)@include('partials.charts.days', ['g' => $byDay['grid'], 'question' => ($f['metric'] === \App\Support\Metrics\MetricRegistry::INVOICED ? 'في أيِّ يومٍ نفوتر؟' : 'في أيِّ يومٍ نبيع؟') . ' آخرُ ١٣ أسبوعاً', 'invoiced' => $f['metric'] === \App\Support\Metrics\MetricRegistry::INVOICED,
    'cur' => \App\Support\Money\CurrencyCode::label($byDay['currency']), 'gap' => $byDay['gap'], 'open' => fn (string $day) => $ev(['from' => $day, 'to' => $day]),
    'money' => fn (?string $v) => $money(\App\Support\Money\Money::of($v, $byDay['currency'])->toString())])@endif

{{-- ٤: ما العمل --}}
@if (! $within)@include('companysales._followup', ['action' => route('companysales.followup'), 'reject' => route('companysales.followup.reject'), 'company' => $f['company'], 'fresh' => 'تابِع هذا الانخفاض بمهمّة',
    'why' => 'اقترحها راصدُ المبيعات عن الفترة ' . ($next['draft']['from'] ?? '') . ' إلى ' . ($next['draft']['to'] ?? '') . '. لا تُنشأ حتى تعتمدها.', 'extra' => 'metric'])@endif

{{-- ٥: من أين الرقم --}}
<section class="sl-src" aria-labelledby="sl-h3"><h3 id="sl-h3">من أين هذا الرقم</h3>
    <dl><div><dt>التعريف</dt><dd>{{ $a['definition'] }}</dd></div>
        <div><dt>المصدر</dt><dd>{{ $def->documents }} كما استُوردت من أودو للقراءة. لا يدخل فيها مستندٌ مسجَّلٌ في Hub.</dd></div>
        <div><dt>اكتمل الاستيراد حتى</dt><dd>@if ($a['complete_through'])<time datetime="{{ $a['complete_through'] }}"><bdi dir="ltr">{{ \Carbon\CarbonImmutable::parse($a['complete_through'])->format('Y-m-d H:i') }}</bdi></time>@else لم يكتمل بعد @endif</dd></div></dl>
</section>
@endif
@endsection
