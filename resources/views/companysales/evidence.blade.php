@extends('layouts.app')
@section('title', 'مستندات الرقم')
@section('content')
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">🧾</span><div><h2>{{ $def->documents }} خلف الرقم</h2><p>{{ $company }}، من {{ $range->from() }} إلى {{ $range->to() }}@if ($within)، {{ $within }}@endif @if ($label)، {{ $label }}@endif</p></div>
    <div class="spacer"></div><a class="btn ghost sm" href="{{ $back }}">العودة إلى المقارنة</a>
</div>
<p class="sl-sum"><span>{{ $def->label }} من هذه المستندات</span> @if ($total !== null)<b><bdi dir="ltr">{{ $total }}</bdi> <small>{{ $currency }}</small></b>@else<b class="nil">غير متاح: سعرُ صرفٍ ناقص</b>@endif</p>
@if ($rows->isEmpty())
    @include('partials.empty', ['text' => 'لا مستنداتَ مستوردةٌ بهذه الشروط في هذه الفترة.', 'art' => 'search', 'cta' => $back, 'ctaLabel' => 'العودة إلى المقارنة'])
@else
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">المستندات خلف الرقم، الأحدث أوّلاً</caption>
    <thead><tr><th scope="col">المستند</th><th scope="col">اليوم</th>@if ($customers)<th scope="col">العميل</th>@endif<th scope="col">{{ $def->key === 'sales.invoiced' ? 'النوع' : 'القناة' }}</th><th scope="col">الشركة في المصدر</th><th scope="col">{{ $label ? 'مبلغُ هذا البند قبل الضريبة' : 'المبلغ قبل الضريبة' }}</th></tr></thead>
    <tbody>@foreach ($rows as $r)<tr><th scope="row"><bdi>{{ $r['name'] }}</bdi></th><td class="mono">{{ $r['day'] }}</td>@if ($customers)<td>{{ $r['customer'] ?? '—' }}</td>@endif
        <td>{{ $def->key === 'sales.invoiced' ? ($r['refund'] ? 'مرتجع' : 'فاتورة') : ($r['channel'] ?: 'بلا قناة') }}</td><td>{{ $r['source'] }}</td><td class="mono"><bdi dir="ltr">{{ $r['amount'] }}</bdi> {{ $r['currency'] }}</td></tr>@endforeach</tbody>
</table></div>
@include('partials.pagination', ['paginator' => $rows])
<p class="sub">@if ($through)قُرئت من أودو حتى <bdi dir="ltr">{{ $through }}</bdi>. @else لم تكتمل قراءتُها من أودو بعد. @endif كلُّ مبلغٍ بعملة مستنده، والمجموعُ أعلاه بـ{{ $currency }}.@unless ($customers) أسماءُ العملاء لا تظهر لحسابك.@endunless</p>
@endif
@endsection
