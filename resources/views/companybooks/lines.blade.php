@extends('layouts.app')
@section('title', 'سطور الدفتر')
@section('content')
@include('companybooks._head', ['title' => $e['label'], 'sub' => $companies[$f['company']] . '، ' . (isset($open['from']) ? 'من ' . $open['from'] . ' إلى ' . $open['to'] : 'من أوّل قيدٍ حتى ' . $open['to']) . (isset($open['cash']) ? '، الأطرافُ المقابلة لقيود النقد' : ''),
    'back' => route('companybooks.index', ['company' => $f['company']]), 'ask' => false])
@if ($e['state'] !== 'ok')<p class="sl-note bad" role="alert">{{ $e['reason'] }}.</p>
@else
<p class="sl-sum"><span>مدين <bdi dir="ltr">{{ $money($e['debit']) }}</bdi> − دائن <bdi dir="ltr">{{ $money($e['credit']) }}</bdi> =</span> <b><bdi dir="ltr">{{ $money($e['total']) }}</bdi> <small>{{ $cur }}</small></b></p>
@if ($e['notes'])<ul class="sl-notes">@foreach ($e['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
@if ($rows->isEmpty())
    @include('partials.empty', ['text' => 'لا سطورَ مرحّلةٌ بهذه الشروط.', 'cta' => route('companybooks.index', ['company' => $f['company']]), 'ctaLabel' => 'العودة إلى الدفاتر'])
@else
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">سطور الدفتر، الأحدث أوّلاً</caption>
    <thead><tr><th scope="col">القيد</th><th scope="col">اليوم</th>@isset($open['section'])<th scope="col">الحساب</th>@endisset @if ($books->names)<th scope="col">الطرف</th>@endif<th scope="col">مدين</th><th scope="col">دائن</th></tr></thead>
    <tbody>@foreach ($rows as $x)<tr><th scope="row"><bdi>{{ $x['name'] }}</bdi></th><td>{{ $x['day'] }}</td>@isset($open['section'])<td>{{ $x['account'] }}</td>@endisset @if ($books->names)<td>{{ $x['party'] ?? '—' }}</td>@endif
        <td class="mono"><bdi dir="ltr">{{ $money($x['debit']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($x['credit']) }}</bdi></td></tr>@endforeach</tbody></table></div>
@include('partials.pagination', ['paginator' => $rows])
@unless ($books->names)<p class="sub">أسماءُ الأطراف لا تظهر لحسابك.</p>@endunless
@endif
@endif
@endsection
