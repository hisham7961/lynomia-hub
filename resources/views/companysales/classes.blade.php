@extends('layouts.app')
@section('title', 'الأصناف بحصّتها من المبيعات')
@section('content')
@php $names = \App\Support\Metrics\Commerce\AbcRanking::CLASSES; $m = fn (?string $v) => $v === null ? '—' : \App\Support\Money\Money::group($v); $url = fn (string $c) => route('companysales.classes', ['company' => $company, 'class' => $c]); @endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">🧾</span><div><h2>أيُّ الأصناف يصنع المبيعات</h2><p>{{ $companyName }}@if ($c['window'])، من {{ $c['window']['from'] }} إلى {{ $c['window']['to'] }}@endif</p></div>
    <div class="spacer"></div><a class="btn ghost sm" href="{{ route('companysales.index', ['company' => $company]) }}">مبيعات الشركة</a>
</div>
@if ($c['state'] !== 'ok')
    <p class="sl-note bad">{{ $c['reason'] }}.</p>
@elseif (! $c['entries'])
    @include('partials.empty', ['text' => $c['unnamed'] !== null ? 'لا صنفَ مبيعاً في السنة الماضية: بيع ' . $m($c['unnamed']) . ' ' . $cur . ' في بنودٍ بلا منتج.' : 'لا أوامرَ بيعٍ مؤكّدةٌ في السنة الماضية. هذا صفرٌ مقروءٌ من المصدر.'])
@else
<nav class="tabs" aria-label="الفئة"><a class="tab {{ $class === '' ? 'on' : '' }}" @if ($class === '') aria-current="true" @endif href="{{ route('companysales.classes', ['company' => $company]) }}">الكلّ {{ count($c['entries']) }}</a>
    @foreach ($c['classes'] as $k => $x)<a class="tab {{ $class === $k ? 'on' : '' }}" @if ($class === $k) aria-current="true" @endif href="{{ $url($k) }}">{{ $k === '-' ? $names[$k] : 'الفئة ' . $names[$k] }} {{ $x['count'] }}</a>@endforeach</nav>
<section class="sl-why" aria-labelledby="sl-c1"><h3 id="sl-c1">{{ $class === '' ? 'الأصناف، الأعلى مبيعاً أوّلاً' : ($class === '-' ? 'أصنافٌ صافي مبيعاتها صفرٌ أو سالب' : 'الفئة ' . $names[$class]) }}</h3>
    <p class="sub">أصنافُ الفئة أ تصنع أوّلَ {{ $c['limits'][0] }}% من المبيعات المؤكّدة قبل الضريبة، والفئةُ ب ما يليها حتى {{ $c['limits'][0] + $c['limits'][1] }}%، والبقيّةُ ج. والصنفُ الذي يعبر الحدَّ داخلٌ في الفئة الأعلى. {{ \App\Support\Metrics\Commerce\Coverage::RETURNS }}</p>
    @if ($c['unnamed'] !== null)<p class="sl-note">وبيع <bdi dir="ltr">{{ $m($c['unnamed']) }}</bdi> {{ $cur }} في بنودٍ بلا منتج: ليست صنفاً، فهي خارجَ الفئات والمجموع أدناه.</p>@endif
    <div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">الأصناف بحصّتها من المبيعات</caption>
        <thead><tr><th scope="col">الصنف</th><th scope="col">الفئة</th><th scope="col">المبيعات ({{ $cur }})</th><th scope="col">الحصّة</th><th scope="col">التراكميّ</th>@if ($stock)<th scope="col">المخزون</th>@endif</tr></thead>
        <tbody>@foreach ($rows as $r)<tr><th scope="row"><a href="{{ route('companysales.evidence', ['company' => $company, 'metric' => 'sales.confirmed', 'from' => $c['window']['from'], 'to' => $c['window']['to'], 'by' => 'product', 'group' => $r['key']]) }}">{{ $r['name'] }}</a></th><td>{{ $names[$r['class']] }}</td>
            <td class="mono"><bdi dir="ltr">{{ $m($r['amount']) }}</bdi></td><td class="mono">{{ $r['share'] === null ? '—' : $r['share'] . '%' }}</td><td class="mono">{{ $r['cumulative'] === null ? '—' : $r['cumulative'] . '%' }}</td>
            @if ($stock)<td><a href="{{ route('companystock.item', ['company' => $company, 'item' => $r['key']]) }}">مخزونُه</a></td>@endif</tr>@endforeach</tbody>
        <tfoot><tr><th scope="row">مجموعُ {{ $class === '' ? 'الأصناف كلِّها' : 'هذه الفئة' }}</th><td></td><td class="mono"><bdi dir="ltr">{{ $m($sum) }}</bdi></td><td></td><td></td>@if ($stock)<td></td>@endif</tr></tfoot></table></div>
    @include('partials.pagination', ['paginator' => $rows])
</section>
@endif
@endsection
