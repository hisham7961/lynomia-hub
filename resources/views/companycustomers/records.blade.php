@extends('layouts.app')
@section('title', $title)
@section('content')
@php $m = fn (?string $v) => $v === null ? '—' : \App\Support\Money\Money::group($v); $back = route('companycustomers.index', ['company' => $company]);
    $cur = $currency === null ? '' : \App\Support\Money\CurrencyCode::label($currency);
    $ev = fn (string $k) => $window === null ? $back : route('companysales.evidence', ['company' => $company, 'metric' => 'sales.confirmed', 'from' => $window['from'], 'to' => $window['to'], 'by' => 'customer', 'group' => $k]); @endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">👥</span><div><h2>{{ $title }}</h2><p>{{ $companyName }}، {{ $rows->total() }}@if ($window)، من {{ $window['from'] }} إلى {{ $window['to'] }}@endif</p></div>
    <div class="spacer"></div><a class="btn ghost sm" href="{{ $back }}">العودة إلى العملاء</a>
</div>
@if ($rows->isEmpty())
    @include('partials.empty', ['text' => $reason ?? 'لا شيءَ في هذه القائمة الآن.', 'art' => 'search', 'cta' => $back, 'ctaLabel' => 'العودة إلى العملاء'])
@else
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">{{ $title }}</caption>
@if ($kind === 'subscriptions')
    <thead><tr><th scope="col">الاشتراك</th>@if ($names)<th scope="col">العميل</th>@endif<th scope="col">شهرياً</th><th scope="col">بدأ</th><th scope="col">ينتهي</th><th scope="col">الفاتورة القادمة</th></tr></thead>
    <tbody>@foreach ($rows as $r)<tr><th scope="row"><bdi>{{ $r['name'] }}</bdi></th>@if ($names)<td>{{ $r['customer'] ?? '—' }}</td>@endif<td class="mono">@if ($r['monthly'] === null)غيرُ معلوم@else<bdi dir="ltr">{{ $m($r['monthly']) }}</bdi> {{ $r['currency'] }}@endif</td>
        <td class="mono">{{ $r['starts'] ?? '—' }}</td><td class="mono">{{ $r['ends'] ?? 'بلا نهاية' }}</td><td class="mono">{{ $r['next_invoice'] ?? '—' }}</td></tr>@endforeach</tbody>
@else
    <thead><tr><th scope="col">العميل</th><th scope="col">آخرُ أمر</th>@if ($kind === 'lapsed')<th scope="col">أيّامُ الصمت</th><th scope="col">فجوتُه المعتادة</th><th scope="col">أطولُ انقطاعٍ سابق</th>@endif<th scope="col">الأوامر</th><th scope="col">المبيعات ({{ $cur }})</th></tr></thead>
    <tbody>@foreach ($rows as $r)<tr><th scope="row"><a href="{{ $ev($r['key']) }}">{{ $r['name'] }}</a></th><td class="mono">{{ $r['last'] }}</td>
        @if ($kind === 'lapsed')<td class="mono">{{ $r['silent'] }}</td><td class="mono">{{ $r['every'] }}</td><td class="mono">{{ $r['longest'] }}</td>@endif<td class="mono">{{ $r['orders'] }}</td><td class="mono"><bdi dir="ltr">{{ $m($r['amount']) }}</bdi></td></tr>@endforeach</tbody>
@endif
</table></div>
@include('partials.pagination', ['paginator' => $rows])
@if ($kind === 'subscriptions' && ! $names)<p class="sub">أسماءُ العملاء لا تظهر لحسابك.</p>@endif
@endif
@endsection
