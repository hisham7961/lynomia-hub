@extends('layouts.app')
@section('title', 'السوق والمنافسون')
@section('content')
@php
    use App\Support\Insights\Strategy\Market\{PriceBeside, RivalBook};
    use App\Support\Platform\Counted;
    $to = fn (array $r) => route('market.rival', ['id' => $r['rival_id'], 'company' => $company]) . '#i-' . $r['id'];
    $by = collect($rows)->groupBy('rival_id');
    $loose = array_values(array_filter($side['loose'], fn ($r) => $r['state'] === 'shown'));
    $left = $more + max(0, count($loose) - 30);
@endphp
<div class="lx-head" style="--mh:var(--azure)"><span class="lx-ico" aria-hidden="true">🔭</span><div><h2>السوق والمنافسون</h2><p>أسعارُ من ينافسنا بيومها ورابطها ومن رآها، بجانب أسعارنا</p></div>@if ($companies)<div class="spacer"></div><a class="btn" href="{{ route('markets.index', ['company' => $company]) }}">أسواقٌ ندرسها</a><a class="btn" href="{{ route('market.pages', ['company' => $company]) }}">صفحاتٌ نراقبها</a>@endif</div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ لها «السوق والمنافسون» بعد. يُفعَّل لكلِّ شركةٍ من مركز القدرات.' : 'لم تُفعَّل متابعةُ السوق لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@include('strategy._company', ['to' => 'market.index'])
@if ($rivals->isEmpty())
    @include('partials.empty', ['text' => 'لا منافسَ مسجلاً لهذه الشركة.'] + (hub_can($reader, 'competitors', 'a') ? ['cta' => route('m.create', 'competitors'), 'ctaLabel' => 'أضف منافساً'] : []))
@else
<section class="sl-change" aria-labelledby="mk-now"><h3 id="mk-now">أين نقف من أسعارهم</h3><p class="sl-fig">{{ RivalBook::sentence($side['offers']) }}</p>
    @if (! RivalBook::seesPrices($reader))<p class="sl-note">أسعارُ المنافسين محجوبةٌ عن دورك.</p>@endif
    @if ($gaps['old'] || $gaps['none'] || $gaps['loose'] || $gaps['again'])<ul class="sl-notes" id="old">
        @if ($gaps['old'])<li>{{ Counted::of($gaps['old'], 'price') }} لم يره أحدٌ منذ أكثر من {{ Counted::of(PriceBeside::maxAge(), 'day') }}، فخرج من المقارنة حتى يُرى من جديد.</li>@endif
        @if ($gaps['none'])<li>{{ Counted::of($gaps['none'], 'item') }} بلا سعر.</li>@endif
        @if ($gaps['again'])<li>{{ Counted::of($gaps['again'], 'item') }} تغيّر بعد ربطه، ويحتاج من يؤكد الربط.</li>@endif
        @if ($gaps['loose'])<li>{{ Counted::of($gaps['loose'], 'item') }} لم يُربط بما نبيعه. الربطُ بيد إنسان، ولا يُقترح من تشابه الأسماء.</li>@endif</ul>@endif
</section>

@foreach ($side['offers'] as $o)
<section class="sl-why"><header><h3><a href="{{ $o['ours']['link'] }}">{{ $o['ours']['name'] }}</a></h3><b>@if ($o['ours']['price'])سعرنا <bdi>{{ RivalBook::money($o['ours']['price']) }}</bdi> {{ $o['ours']['period_label'] }}@else{{ $o['ours']['why'] }}@endif</b></header>
    @if ($a = $o['among'])<p class="sub">الوسيط من {{ Counted::of($a['count'], 'price') }}: <bdi>{{ RivalBook::money($a['middle']) }}</bdi>. أدناها <bdi>{{ RivalBook::money($a['low']) }}</bdi> وأعلاها <bdi>{{ RivalBook::money($a['high']) }}</bdi>.</p>
    @elseif ($o['compared'])<p class="sub">الشريطُ سعرُهم على أساس سعرنا، والعلامةُ سعرُنا.</p>@endif
    <ol class="sl-bars one">@foreach ($o['items'] as $r)@include('market._beside', ['r' => $r, 'top' => $o['top'], 'href' => $to($r)])@endforeach</ol></section>
@endforeach
@if ($loose)<section class="sl-src" aria-labelledby="mk-loose"><h3 id="mk-loose">خارج المقارنة</h3><ul class="wq-acted">@foreach (array_slice($loose, 0, 30) as $r)
    <li><span><a href="{{ $r['ours'] === null && $mayWrite ? route('market.rival', ['id' => $r['rival_id'], 'company' => $company, 'link' => $r['id']]) . '#i-' . $r['id'] : $to($r) }}">{{ $r['name'] }}</a>، {{ $r['rival'] }}</span>
        <small>{{ $r['ours'] === null ? 'لم يُربط بما نبيعه' : implode('. ', $r['beside']['why']) }}@if ($r['price'])، <bdi>{{ RivalBook::money($r['price']['money']) }}</bdi> في <bdi>{{ $r['price']['seen_on'] }}</bdi>@endif</small></li>@endforeach</ul></section>@endif
@if ($left)<p class="wq-nil">وبقي {{ Counted::of($left, 'item') }} غير معروض. افتح المنافسَ لترى أصنافَه كلَّها.</p>@endif

<section class="sl-src" aria-labelledby="mk-riv"><h3 id="mk-riv">المنافسون</h3><ul class="wq-acted">@foreach ($rivals as $c)@php $mine = $by[$c->id] ?? collect(); $last = $mine->max(fn ($r) => $r['price']['seen_on'] ?? null); $said = RivalBook::undated($reader, $c); @endphp
    <li><span><a href="{{ route('market.rival', ['id' => $c->id, 'company' => $company]) }}">{{ RivalBook::name($reader, $c) }}</a>@if ($c->status && $c->status !== 'نشط')، {{ $c->status }}@endif</span>
        <small>{{ $mine->isEmpty() ? 'لا صنفَ مسجلاً له' : Counted::of($mine->count(), 'item') }}@if ($last)، آخر سعر <bdi>{{ $last }}</bdi>@endif</small>
        @if ($said && $mine->isEmpty())<small class="wide">في سجله بلا تاريخ: {{ \Illuminate\Support\Str::limit($said, 140) }}</small>@endif</li>@endforeach</ul></section>
@endif
@endif
@endsection
