@extends('layouts.app')
@section('title', 'ماذا سينفد ومتى')
@section('content')
@php $n = fn (?string $v) => $v === null ? '—' : \App\Support\Money\Money::group($v); $abc = \App\Support\Metrics\Commerce\AbcRanking::CLASSES; @endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">📦</span><div><h2>ماذا سينفد ومتى</h2><p>من مخزون أودو وأوامر بيعه وشرائه، للقراءة. لا يُنشأ من هنا أمرُ شراء</p></div>
    @if ($company !== '')<div class="spacer"></div><a class="btn ghost sm" href="{{ route('companysales.index', ['company' => $company]) }}">مبيعات الشركة</a>@endif
</div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ لها «مخزون أودو ومشترياته» بعد. يُفعَّل لكلِّ شركةٍ من مركز القدرات، بعد ربطها بحساب أودو.' : 'لم يُفعَّل مخزونُ أودو لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@if (count($companies) > 1)
<form method="GET" action="{{ route('companystock.index') }}" class="sl-ask" aria-label="اختيار الشركة">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $c)<option value="{{ $id }}" @selected($id === $company)>{{ $c }}</option>@endforeach</select></label><button class="btn">عرض</button></form>
@endif
@if ($s['state'] !== 'ok')<p class="sl-note bad">الكميّات: {{ $s['reason'] }}.</p>
@else
@php $notes = array_unique([...$s['stock']['notes'], ...$s['sales']['notes'], ...$s['purchases']['notes']]); @endphp
@if ($s['sales']['state'] !== 'ok')<p class="sl-note bad">معدّلُ البيع غيرُ معلوم: {{ $s['sales']['reason'] }}. المعروضُ الكميّاتُ وحدَها.</p>@endif
@if ($s['purchases']['state'] !== 'ok')<p class="sl-note bad">ما طُلب من المورّدين غيرُ معلوم: {{ $s['purchases']['reason'] }}. فلا تُقترح كميّة، ولا يُحكم على صنفٍ قد يكون توريدُه في الطريق.</p>@endif
@if ($notes)<ul class="sl-note sl-notes">@foreach ($notes as $x)<li>{{ $x }}</li>@endforeach</ul>@endif

<nav class="tabs" aria-label="حالُ الأصناف">@foreach (\App\Support\Insights\Commerce\StockScreen::filters() as $k => $x)<a class="tab {{ $k === $s['filter'] ? 'on' : '' }}" @if ($k === $s['filter']) aria-current="true" @endif href="{{ route('companystock.index', ['company' => $company, 'state' => $k]) }}">{{ $x }} {{ $s['counts'][$k] }}</a>@endforeach</nav>

<section class="sl-why" aria-labelledby="sk-h1"><h3 id="sk-h1">{{ $s['filter'] === 'needs' ? ($s['counts']['needs'] ? 'يحتاج قراراً: ' . \App\Support\Platform\Counted::of($s['counts']['needs'], 'item') : 'لا صنفَ يحتاج قراراً الآن') : \App\Support\Insights\Commerce\StockScreen::filters()[$s['filter']] }}</h3>
@if ($s['rows']->isEmpty())
    <p class="sub">{{ $s['counts']['all'] === 0 ? 'لا أصنافَ مخزنيّةٌ في المصدر لهذه الشركة.' : 'لا صنفَ في هذه الحال.' }}@if ($s['counts']['unknown']) و<a href="{{ route('companystock.index', ['company' => $company, 'state' => 'unknown']) }}">{{ $s['counts']['unknown'] }} غيرُ معلومة</a>: لم يُحكم عليها.@endif</p>
@else
    <p class="sub">الشريطُ أيّامٌ يكفيها المتاحُ بمعدّل بيعه، والعلامةُ مهلةُ طلبٍ جديد، أو موعدُ التوريد القادم إن لم تُعلم. المقياسُ 60 يوماً.</p>
    <ol class="sl-bars one">@foreach ($s['rows'] as $r)
        @php $reach = $r['lead'] ?? ($r['arrives'] === null ? null : max(0, (int) now()->startOfDay()->diffInDays($r['arrives'], false))); @endphp
        <li class="{{ in_array($r['state'], ['out', 'short'], true) ? 'dn' : 'up' }}">
            <div class="who"><b><a href="{{ route('companystock.item', ['company' => $company, 'item' => $r['key']]) }}">{{ $r['name'] }}</a></b>
                <small><em>{{ \App\Support\Metrics\Commerce\StockBook::STATES[$r['state']] }}</em>@if (($r['class'] ?? '-') !== '-')، فئة {{ $abc[$r['class']] }}@endif<br>المتاح {{ $n($r['free']) }}@if ($r['unit']) {{ $r['unit'] }}@endif{{ '' }}@if ($r['rate'] !== null)، يُباع {{ $n($r['rate']) }} كلَّ يوم@endif{{ '' }}@if ($r['incoming'] !== null && $r['incoming'] !== '0')، وفي الطريق {{ $n($r['incoming']) }}@if ($r['late']) فات موعدُها@elseif ($r['arrives']) تصل <bdi>{{ $r['arrives'] }}</bdi>@endif{{ '' }}@endif</small></div>
            <div class="track" aria-hidden="true">@if ($r['cover'] !== null)<i style="--w:{{ min(100, (int) round($r['cover'] * 100 / 60)) }}%"></i>@endif @if ($reach !== null)<s style="--w:{{ min(100, (int) round($reach * 100 / 60)) }}%"></s>@endif</div>
            <div class="val">@if ($r['cover'] === null)<small>{{ $r['why'] ?? 'لا بيعَ في 90 يوماً' }}</small>@else{{ $r['cover'] === 0 ? 'لا رصيد' : \App\Support\Platform\Counted::of((int) $r['cover'], 'day') }} @endif
                <small>@if ($r['suggest'] !== null)اطلب نحو {{ $n($r['suggest']) }}@elseif ($r['cover'] !== null){{ $r['suggest_why'] }}@endif</small></div></li>@endforeach</ol>
    @include('partials.pagination', ['paginator' => $s['rows']])
@endif
</section>

@if ($next)@include('companysales._followup', ['action' => route('companystock.followup'), 'reject' => route('companystock.followup.reject'), 'fresh' => 'تابِع ما ينفد بمهمّة', 'why' => 'اقترحها راصدُ المخزون من الأصناف التي تنفد قبل توريدها. لا تُنشأ حتى تعتمدها.'])@endif

<section class="sl-src" aria-labelledby="sk-h2"><h3 id="sk-h2">كيف تُحسب</h3>
    <dl><div><dt>المتاح</dt><dd>مجموعُ المواقع الداخلية ناقصُ المحجوز. بلا قيمةٍ ماليّة: المصدرُ لا يعطي تكلفةَ المخزون.</dd></div>
        <div><dt>البيعُ اليوميّ</dt><dd>كميّةُ الأوامر المؤكّدة في آخر {{ \App\Support\Metrics\Commerce\StockBook::RATE_DAYS }} يوماً مكتملاً على أيّامها. وأيّامُ نفاد الصنف تُنزل معدّلَه عن طلبه الحقيقيّ. {{ \App\Support\Metrics\Commerce\Coverage::RETURNS }}</dd></div>
        <div><dt>الوحدة</dt><dd>{{ \App\Support\Metrics\Commerce\StockBook::UNITS }} وصنفٌ لم تُذكر وحدتُه بجانب رقمه لم يذكرها المصدر.</dd></div>
        <div><dt>مهلةُ التوريد</dt><dd>من يوم الطلب إلى الموعد المخطَّط، في {{ \App\Support\Metrics\Commerce\StockBook::LEAD_MIN }} أوامرَ وصلت كاملةً للصنف أو لمورّده الأخير. وإلا فمن الإعدادات: {{ $s['policy']['lead'] === null ? 'لم تُدخَل، فمن لا مهلةَ له بلا اقتراح' : \App\Support\Platform\Counted::of((int) $s['policy']['lead'], 'day') }}. يومُ الوصول الفعليّ لا يحمله المصدرُ المستورد.</dd></div>
        <div><dt>الاقتراح</dt><dd>ما يكفي المهلةَ و{{ \App\Support\Platform\Counted::of((int) $s['policy']['safety'], 'day') }} احتياطاً و{{ \App\Support\Platform\Counted::of((int) $s['policy']['order'], 'day') }} بعدها، ناقصَ المتاح وما في الطريق. ومتى نزلا عن حدٍّ أدنى كُتب للصنف في صفحته حان طلبُه، ولا يقلّ المقترحُ عمّا يبلغه. وما في الطريق توريدٌ إن وصل قبل أن ينفد الصنفُ وكفى حتى نهاية المهلة. وما فات موعدُه بأكثرَ من {{ \App\Support\Metrics\Commerce\StockBook::DEAD_DAYS }} يوماً لا يُعوَّل عليه.</dd></div>
        @if ($s['unclassified'])<div><dt>خارجَ القائمة</dt><dd>{{ \App\Support\Platform\Counted::of($s['unclassified'], 'item') }} مبيعةٌ لم يقل المصدرُ أهي مخزون، ولا رصيدَ لها فيه.</dd></div>@endif
        <div><dt>آخرُ يومٍ مكتمل</dt><dd>الكميّات {{ $s['stock']['as_of'] }}@if ($s['sales']['as_of'])، المبيعات {{ $s['sales']['as_of'] }}@endif{{ '' }}@if ($s['purchases']['as_of'])، المشتريات {{ $s['purchases']['as_of'] }}@endif</dd></div></dl></section>
@endif
@endif
@endsection
