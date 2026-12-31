{{-- كم بقي من كلِّ أمر بيعٍ بعد تكلفته: الأرقامُ من `OrderMargins`، والناقصُ يُقال ناقصاً --}}
@use('App\Support\Platform\Counted')
<form method="GET" action="{{ route('pricing') }}" class="sl-ask" aria-label="اختيار الشركة والفترة"><input type="hidden" name="view" value="orders"><input type="hidden" name="show" value="{{ $show }}">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $f['company'])>{{ $n }}</option>@endforeach</select></label>
    <label>الفترة <select class="inp" name="period" data-submit-on-change>@foreach (\App\Support\Insights\Sales\SalesScreen::PERIODS as $k => $n)<option value="{{ $k }}" @selected($k === $f['period'])>{{ $n }}</option>@endforeach</select></label>
    @if ($f['period'] === 'custom')<label>من <input class="inp" type="date" name="from" value="{{ $f['from'] }}"></label><label>إلى <input class="inp" type="date" name="to" value="{{ $f['to'] }}"></label>@endif
    <button class="btn">عرض</button></form>
@if ($bad)<p class="sl-note bad" role="alert">{{ $bad }}. عُرض الشهرُ حتى أمس.</p>@endif
@if ($a['state'] !== 'ok')<p class="sl-note bad">الهامشُ غيرُ متاح: {{ $a['reason'] }}.</p>
@elseif (! $a['sums'])
    @include('partials.empty', ['text' => 'لا أوامرَ مؤكّدةً في هذه الفترة.'])
@else
@foreach ($a['sums'] as $s)
<p class="sl-sum">@if ($s['margin'] !== null)<span>بقي من المبيعات بعد تكلفتها</span> <b>{{ $fig($s['margin'], $s['currency']) }}</b> @if ($s['pct'] !== null)<span class="mono" dir="ltr">{{ $s['pct'] }}%</span>@endif
    <small>من {{ Counted::after($s['whole'], 'sale') }} مبيعُها {{ $fig($s['whole_revenue'], $s['currency']) }} وتكلفتُها {{ $fig($s['cost'], $s['currency']) }}</small>@else<span class="nil">لا هامشَ بعد: كلُّ أوامر {{ \App\Support\Money\CurrencyCode::label($s['currency']) }} ناقصةُ التكلفة.</span>@endif
    @if ($s['incomplete'])<small>و{{ Counted::of($s['incomplete'], 'sale') }} مبيعُها {{ $fig($s['incomplete_revenue'], $s['currency']) }} <span class="bdg wn">ناقص</span> لأن فيها بنداً بلا تكلفة، فلا هامشَ لها.</small>@endif</p>
@endforeach
@if ($points)@include('partials.charts.points', ['c' => $points, 'items' => $products['items'], 'more' => $products['more'], 'losing' => $products['losing'], 'every' => route('pricing', $f + ['show' => \App\Support\Metrics\Commerce\OrderMargins::ITEMS]), 'question' => 'أيُّ صنفٍ يُباع كثيراً ويبقى منه قليل؟', 'cur' => \App\Support\Money\CurrencyCode::label($products['currency']), 'fig' => \App\Support\Money\Figure::digits(...),
    'url' => fn (string $k) => route('companysales.evidence', ['company' => $f['company'], 'metric' => \App\Support\Metrics\MetricRegistry::CONFIRMED, 'from' => $a['period']['from'], 'to' => $a['period']['to'], 'by' => 'product', 'group' => $k])])@endif
<nav class="tabs" aria-label="أيُّ الأوامر">@foreach (\App\Support\Metrics\Commerce\OrderMargins::SHOW as $k => $n)<a class="tab {{ $k === $show ? 'on' : '' }}" @if ($k === $show) aria-current="page" @endif href="{{ route('pricing', $f + ['show' => $k]) }}">{{ $n }}</a>@endforeach</nav>
@if (! count($rows))
    @include('partials.empty', ['text' => $show === 'loss' ? 'لا أمرَ بيع بأقلَّ من تكلفته ممّا عُرفت تكلفتُه.' : ($show === 'items' ? 'لا صنفَ بيع بأقلَّ من تكلفته ممّا عُرفت تكلفتُه.' : 'لا أوامرَ هنا.')])
@else
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">{{ \App\Support\Metrics\Commerce\OrderMargins::SHOW[$show] }}</caption>
    <thead><tr><th scope="col">{{ $show === 'items' ? 'الصنف' : 'الأمر' }}</th><th scope="col">المبيع</th><th scope="col">التكلفة</th><th scope="col">الهامش</th></tr></thead>
    <tbody>@foreach ($rows as $x)@php $cur = $x['currency'] ?? $a['currency']; @endphp<tr><th scope="row">@if ($show === 'items'){{ $x['name'] }}@else<bdi dir="ltr">{{ $x['name'] }}</bdi><small class="sub">{{ $x['day'] }}@if ($x['customer'])، {{ $x['customer'] }}@endif</small>@endif</th>
        <td class="mono">{{ $fig($x['revenue'], $cur) }}</td><td class="mono">{{ $fig($x['cost'], $cur) }}</td>
        <td>@if ($x['missing'])<span class="bdg wn">ناقص</span><small class="sub">{{ Counted::of($x['missing'], 'entry_line') }} بلا تكلفة</small>@else<span class="mono">{{ $fig($x['margin'], $cur) }}</span>@if ($x['pct'] !== null)<small class="sub"><bdi dir="ltr">{{ $x['pct'] }}%</bdi></small>@endif @endif</td></tr>@endforeach</tbody></table></div>
{{ $rows->links() }}
@endif
@endif
<ul class="sl-notes">@foreach ($a['notes'] as $n)<li>{{ $n }}</li>@endforeach<li>{{ \App\Support\Metrics\Commerce\OrderMargins::DEFINITION }}</li><li>{{ \App\Support\Metrics\Commerce\Coverage::RETURNS }}</li><li>أودو يكتب صفراً حين لا يعرف التكلفة، فالصفرُ هنا نقصٌ لا بيعٌ بلا كلفة.</li></ul>
