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
    @include('partials.empty', ['text' => $unread['before'] || $unread['after'] ? "لا أوامرَ مؤكّدةً من {$a['period']['from']} إلى {$a['period']['to']}. وبقيّةُ الفترة لم تُستورد." : 'لا أوامرَ مؤكّدةً في هذه الفترة.'])
@else
@foreach ($a['sums'] as $s)
<p class="sl-sum">@if ($s['margin'] !== null)<span>بقي من المبيعات بعد تكلفتها</span> <b>{{ $fig($s['margin'], $s['currency']) }}</b> @if ($s['pct'] !== null)<span class="mono" dir="ltr">{{ $s['pct'] }}%</span>@endif
    <small>من {{ Counted::after($s['whole'], 'sale') }} مبيعُها {{ $fig($s['whole_revenue'], $s['currency']) }} وتكلفتُها {{ $fig($s['cost'], $s['currency']) }}</small>@else<span class="nil">لا هامشَ بعد: كلُّ أوامر {{ \App\Support\Money\CurrencyCode::label($s['currency']) }} ناقصةُ التكلفة.</span>@endif
    @if ($s['incomplete'])<small>و{{ Counted::of($s['incomplete'], 'sale') }} مبيعُها {{ $fig($s['incomplete_revenue'], $s['currency']) }} <span class="bdg wn">ناقص</span> لأن فيها بنداً بلا تكلفة، فلا هامشَ لها.</small>@endif</p>
@endforeach
@if ($points)@include('partials.charts.points', ['c' => $points, 'items' => $products['items'], 'more' => $products['more'], 'losing' => $products['losing'], 'loose' => $products['loose'], 'every' => route('pricing', $f + ['show' => \App\Support\Metrics\Commerce\OrderMargins::ITEMS]), 'question' => 'أيُّ صنفٍ يُباع كثيراً ويبقى منه قليل؟', 'cur' => \App\Support\Money\CurrencyCode::label($products['currency']), 'fig' => \App\Support\Money\Figure::digits(...),
    'url' => fn (string $k) => route('companysales.evidence', ['company' => $f['company'], 'metric' => \App\Support\Metrics\MetricRegistry::CONFIRMED, 'from' => $a['period']['from'], 'to' => $a['period']['to'], 'by' => 'product', 'group' => $k])])@endif
@php $elsewhere = $products === null ? [] : array_filter($a['sums'], fn (array $s) => $s['currency'] !== $products['currency']); $label = \App\Support\Money\CurrencyCode::label(...); @endphp
@if ($elsewhere)<p class="sl-note">{{ $points ? 'الرسمُ بـ' . $label($products['currency']) . ' وحدَها' : 'لا رسمَ بـ' . $label($products['currency']) . ': أقلُّ من ثلاثة أصنافٍ لها نسبة' }}. وبيع بعملةٍ أخرى أيضاً: @foreach ($elsewhere as $s)<a href="{{ route('pricing', $f + ['show' => $show, 'cur' => $s['currency']]) }}">{{ $label($s['currency']) }} ({{ Counted::of($s['orders'], 'sale') }})</a>@if (! $loop->last)، @endif @endforeach.</p>@endif
@if ($a['refunds'] === null)<p class="sub">المرتجعُ في هذه الأيام غيرُ معلوم: لم يكتمل استيرادُ فواتيرها.</p>
@elseif ($a['refunds'])<p class="sl-note">رُدّ في هذه الأيام @foreach ($a['refunds'] as $x){{ $fig($x['amount'], $x['currency']) }}@if (! $loop->last)، و@endif @endforeach قبل الضريبة، ولم يُطرح من الهامش: قد يكون لبيعٍ قبلها.</p>@endif
<nav class="tabs" aria-label="أيُّ الأوامر">@foreach (\App\Support\Metrics\Commerce\OrderMargins::SHOW as $k => $n)<a class="tab {{ $k === $show ? 'on' : '' }}" @if ($k === $show) aria-current="page" @endif href="{{ route('pricing', $f + ['show' => $k]) }}">{{ $n }}</a>@endforeach</nav>
{{-- «لا خسارة» قولٌ عن كلِّ شيء: فما لم يُقرأ يُقال قبله --}}
@php $asksLoss = in_array($show, ['loss', 'items'], true); $short = array_sum(array_column($a['sums'], 'incomplete')); $lacks = $asksLoss && ($short || $loose || $unread['before'] || $unread['after']); @endphp
@if ($lacks)<p class="sl-note">ولا يُعرف أخسر ما يلي:@if ($short) <a href="{{ route('pricing', $f + ['show' => 'missing']) }}">{{ Counted::of($short, 'sale') }} بلا تكلفةٍ كاملة</a>.@endif @if ($loose) {{ Counted::of($loose, 'entry_line') }} بلا صنفٍ في أودو.@endif @if ($unread['before']) ما قبل <bdi dir="ltr">{{ $a['period']['from'] }}</bdi>: لم يُستورد.@endif @if ($unread['after']) ما بعد <bdi dir="ltr">{{ $a['period']['to'] }}</bdi>: لم يكتمل استيرادُه.@endif</p>@endif
@if (! count($rows))
    @include('partials.empty', ['text' => ! $asksLoss ? 'لا أوامرَ هنا.' : ($show === 'loss' ? 'لا أمرَ' : 'لا صنفَ') . ' بيع بأقلَّ من تكلفته' . ($lacks ? ' فيما قُرئت تكلفتُه.' : ' في هذه الفترة، بأيِّ عملة.')])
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
