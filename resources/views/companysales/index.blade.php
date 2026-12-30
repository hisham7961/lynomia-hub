@extends('layouts.app')
@section('title', 'مبيعات الشركة')
@section('content')
@php
    $q = fn (array $x = []) => route('companysales.index', array_filter($x + ['company' => $f['company'], 'metric' => $f['metric'], 'period' => $f['period'], 'compare' => $f['compare'], 'by' => $f['by']]
        + ($f['period'] === 'custom' ? ['from' => $f['from'], 'to' => $f['to'], 'span' => $f['span']] : [])));
    $ev = fn (array $p, ?string $group = null) => route('companysales.evidence', array_filter(['company' => $f['company'], 'metric' => $f['metric'], 'from' => $p['from'], 'to' => $p['to'], 'by' => $group ? $f['by'] : null, 'group' => $group,
        'view' => http_build_query(\Illuminate\Support\Arr::only($f, $f['period'] === 'custom' ? ['period', 'from', 'to', 'span', 'compare', 'by'] : ['period', 'compare', 'by']))]));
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
    <input type="hidden" name="metric" value="{{ $f['metric'] }}"><input type="hidden" name="by" value="{{ $f['by'] }}">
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

<nav class="tabs" aria-label="أيُّ مبيعات">
    @foreach (\App\Support\Metrics\MetricRegistry::all() as $k => $m)<a class="tab {{ $k === $f['metric'] ? 'on' : '' }}" @if ($k === $f['metric']) aria-current="true" @endif href="{{ $q(['metric' => $k]) }}">{{ $m->label }}</a>@endforeach
</nav>

{{-- ١: ما الذي تغيّر --}}
<section class="sl-change" aria-labelledby="sl-h1">
@if ($a['state'] === 'ok')
    <h3 id="sl-h1">@switch($a['direction'])
        @case('up'){{ $def->label }} زادت @break
        @case('down'){{ $def->label }} نقصت @break
        @default{{ $def->label }} لم تتغيّر @endswitch</h3>
    <p class="sl-fig"><bdi dir="ltr">{{ $money($a['delta'], true) }}</bdi> <small>{{ $cur }}</small>
        @if ($a['pct'] !== null)<span><i aria-hidden="true">{{ $a['direction'] === 'down' ? '▼' : ($a['direction'] === 'up' ? '▲' : '=') }}</i> <bdi dir="ltr">{{ $money($a['pct'], true) }}%</bdi></span>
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

{{-- ٢: ما الذي صنع الفرق --}}
@if ($a['state'] === 'ok')
<section class="sl-why" aria-labelledby="sl-h2">
    <header><h3 id="sl-h2">ما الذي صنع الفرق</h3>
        @if (count($def->dimensions) > 1)<nav aria-label="التفصيل حسب">@foreach ($def->dimensions as $d)<a class="tab {{ $d === $f['by'] ? 'on' : '' }}" @if ($d === $f['by']) aria-current="true" @endif href="{{ $q(['by' => $d]) }}">{{ \App\Support\Metrics\SalesQuestion::BY[$d] }}</a>@endforeach</nav>@endif</header>
    @if (! $a['groups'])
        @include('partials.empty', ['text' => 'لا مبيعاتَ في الفترتين. هذا صفرٌ مقروءٌ من المصدر، لا بياناتٌ ناقصة.'])
    @else
    <p class="sub">الأكبرُ أثراً أوّلاً، والبقيّةُ مجموعةً في الآخر. إلى جهةٍ ما زاد، وإلى الأخرى ما نقص، والمقياسُ واحد.</p>
    <ol class="sl-bars">
        @foreach ($a['groups'] as $i => $g)
        @php $dn = str_starts_with($g['delta'], '-'); $open = in_array($g['kind'], ['group', 'none'], true); @endphp
        <li class="{{ $dn ? 'dn' : 'up' }} {{ $g['kind'] }}">
            <div class="who"><b>{{ $g['label'] }}</b>
                <small>@if ($g['present_in'] === 'previous')<em>توقّف</em> @elseif ($g['present_in'] === 'current')<em>جديدٌ في هذه الفترة</em> @endif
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

{{-- ٣: ما العمل --}}
@if ($next['task'] || $next['draft'] || $next['taken'])
<section class="sl-next" id="followup" aria-labelledby="sl-h4">
    @if ($next['task'] && $next['task']['open'])
        <h3 id="sl-h4">المتابعةُ جارية</h3>
        <p><a href="{{ route('m.show', ['tasks', $next['task']['id']]) }}">{{ $next['task']['title'] }}</a> <span class="bdg {{ hub_tone($next['task']['status']) }}">{{ $next['task']['status'] }}</span></p>
    @elseif ($next['taken'])
        <h3 id="sl-h4">المتابعةُ جارية</h3><p class="sub">لهذه الشركة مهمّةُ متابعةٍ مفتوحةٌ عند زميلٍ لك، خارج ما يظهر لحسابك من المهام.</p>
    @elseif ($next['draft'])
        @php $d = $next['draft']; $p = $next['proposal']; @endphp
        <h3 id="sl-h4">{{ $p ? 'مهمّةٌ مقترحةٌ تنتظر قرارك' : 'تابِع هذا الانخفاض بمهمّة' }}</h3>
        <p class="sub">{{ $p ? 'اقترحها راصدُ المبيعات عن الفترة ' . $d['from'] . ' إلى ' . $d['to'] . '. لا تُنشأ حتى تعتمدها.' : 'تُنشأ مهمّةٌ واحدةٌ لهذه الشركة، ورابطُها يعود إلى هذه الأرقام.' }}
            @if ($next['task'])السابقة: <a href="{{ route('m.show', ['tasks', $next['task']['id']]) }}">{{ $next['task']['title'] }}</a> ({{ $next['task']['status'] }}).@endif</p>
        <form method="POST" action="{{ route('companysales.followup') }}" class="sl-task">@csrf
            <input type="hidden" name="company" value="{{ $f['company'] }}"><input type="hidden" name="metric" value="{{ $d['metric'] }}">
            <input type="hidden" name="from" value="{{ $d['from'] }}"><input type="hidden" name="to" value="{{ $d['to'] }}"><input type="hidden" name="compare" value="{{ $d['comparison'] }}"><input type="hidden" name="span" value="{{ $d['span'] ?? '' }}">
            <label class="wide">عنوان المهمّة <input class="inp" name="title" maxlength="200" required value="{{ old('title', $d['title']) }}"></label>
            <label>المسؤول <select class="inp" name="assignee_id"><option value="">بلا مسؤولٍ بعد</option>@foreach ($people as $id => $n)<option value="{{ $id }}" @selected(old('assignee_id') === $id)>{{ $n }}</option>@endforeach</select></label>
            <label>الموعد <input class="inp" type="date" name="due" min="{{ now()->toDateString() }}" value="{{ old('due', $d['due']) }}"></label>
            @foreach (['title', 'assignee_id', 'due'] as $k)@error($k)<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror @endforeach
            <details class="wide"><summary>نصُّ المهمّة</summary><p class="body">{!! nl2br(e($d['body'])) !!}</p><p class="sub">بلا مبالغ، لأن المسؤول قد لا يملك رؤيتَها.</p></details>
            <button class="btn p">{{ $p ? 'اعتمد وأنشئ المهمّة' : 'أنشئ المهمّة' }}</button>
        </form>
        @if ($p)
        <details class="sl-no"><summary class="btn ghost">ارفض الاقتراح</summary>
            <form method="POST" action="{{ route('companysales.followup.reject') }}">@csrf<input type="hidden" name="company" value="{{ $f['company'] }}">
                <label>سبب الرفض <input class="inp" name="reason" maxlength="290" required value="{{ old('reason') }}"></label><button class="btn">أكّد الرفض</button></form></details>
        @error('reason')<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror
        @endif
    @endif
</section>
@endif

{{-- ٤: من أين الرقم --}}
<section class="sl-src" aria-labelledby="sl-h3"><h3 id="sl-h3">من أين هذا الرقم</h3>
    <dl><div><dt>التعريف</dt><dd>{{ $a['definition'] }}</dd></div>
        <div><dt>المصدر</dt><dd>{{ $def->documents }} كما استُوردت من أودو للقراءة. لا يدخل فيها مستندٌ مسجَّلٌ في Hub.</dd></div>
        <div><dt>اكتمل الاستيراد حتى</dt><dd>@if ($a['complete_through'])<time datetime="{{ $a['complete_through'] }}"><bdi dir="ltr">{{ \Carbon\CarbonImmutable::parse($a['complete_through'])->format('Y-m-d H:i') }}</bdi></time>@else لم يكتمل بعد @endif</dd></div></dl>
</section>
@endif
@endsection
