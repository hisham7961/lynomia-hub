@extends('layouts.app')
@section('title', 'التحصيل من العملاء')
@section('content')
@include('companybooks._head', ['title' => 'التحصيل من العملاء', 'sub' => 'الدفعاتُ خلف الرقم، الأحدثُ أوّلاً', 'back' => route('companybooks.index', $keep)])
@if ($s['current'] === null)<p class="sl-note bad">{{ $s['reason'] }}.</p>
@else<p class="sl-sum"><span>من <bdi dir="ltr">{{ $s['period']['from'] }}</bdi> إلى <bdi dir="ltr">{{ $s['period']['to'] }}</bdi></span> <b><bdi dir="ltr">{{ $money($s['current']) }}</bdi> <small>{{ $cur }}</small></b></p>@endif
@if ($s['notes'])<ul class="sl-notes">@foreach ($s['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
@if ($rows === null || $rows->isEmpty())
    @if ($rows)@include('partials.empty', ['text' => 'لا دفعةَ من عميلٍ في هذه الفترة. هذا صفرٌ مقروءٌ من المصدر، لا بياناتٌ ناقصة.'])@endif
@else
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">الدفعات من العملاء</caption>
    <thead><tr><th scope="col">الدفعة</th><th scope="col">اليوم</th>@if ($books->names)<th scope="col">العميل</th>@endif<th scope="col">الدفتر</th><th scope="col">المبلغ</th></tr></thead>
    <tbody>@foreach ($rows as $x)<tr><th scope="row"><bdi>{{ $x['name'] }}</bdi>@if ($x['unclassified'])<br><small>قد تكون تحويلاً داخليّاً</small>@endif</th><td>{{ $x['day'] }}</td>@if ($books->names)<td>{{ $x['party'] ?? '—' }}</td>@endif
        <td>{{ $x['journal'] ?? '—' }}</td><td class="mono"><span><bdi dir="ltr">{{ $money($x['amount']) }}</bdi> {{ \App\Support\Money\CurrencyCode::label($x['currency']) }}</span></td></tr>@endforeach</tbody></table></div>
@include('partials.pagination', ['paginator' => $rows])
@endif
@include('companybooks._source', ['of' => [$s]])
@endsection
