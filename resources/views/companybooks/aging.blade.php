@extends('layouts.app')
@php
    $names = ['receivable' => 'المستحقُّ لنا', 'payable' => 'المستحقُّ علينا'];
    $q = fn (array $x = []) => route('companybooks.aging', array_filter($x + ['side' => $side, 'day' => $day] + $keep));
    $of = $partyName ?? ($bucket ? \App\Support\Metrics\Books\Aging::BUCKETS[$bucket][0] : null);
@endphp
@section('title', $names[$side])
@section('content')
@include('companybooks._head', ['title' => $names[$side], 'sub' => $companies[$f['company']] . '، في نهاية ' . $s['as_of'], 'back' => route('companybooks.index', $keep), 'ask' => false])
<nav class="tabs" aria-label="لنا أم علينا">@foreach ($names as $k => $n)<a class="tab {{ $k === $side ? 'on' : '' }}" @if ($k === $side) aria-current="page" @endif href="{{ $q(['side' => $k]) }}">{{ $n }}</a>@endforeach</nav>
<form method="GET" action="{{ route('companybooks.aging') }}" class="sl-ask" aria-label="اختيار اليوم">
    @foreach (array_filter(['side' => $side, 'party' => $party, 'bucket' => $bucket, 'by' => $by === 'documents' ? $by : null] + $keep) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    <label>في نهاية يوم <input class="inp" type="date" name="day" value="{{ $day }}" max="{{ now()->toDateString() }}" required></label><button class="btn">عرض الأرصدة</button>
</form>
@if ($s['state'] !== 'ok')<p class="sl-note bad">{{ $s['reason'] }}.</p>
@else
<section class="sl-change dfr-doc" aria-labelledby="dfr-h1">
    <header><h3 id="dfr-h1">المجموع <bdi dir="ltr">{{ $money($s['total']) }}</bdi> <small class="dfr-when">{{ $cur }}، والمتأخّرُ <bdi dir="ltr">{{ $money($s['overdue']) }}</bdi>@if ($s['unapplied'] !== null && ! \Brick\Math\BigDecimal::of($s['unapplied'])->isZero()) قبل خصم ما لم يُطابَق <bdi dir="ltr">{{ $money($s['unapplied']) }}</bdi>@endif</small></h3>
        @if ($export)<a class="btn ghost sm" href="{{ route('companybooks.export', ['what' => $side, 'day' => $day] + $keep) }}">تنزيل CSV</a>@endif</header>
    <nav class="dfr-cut" aria-label="بحسب التأخّر"><a href="{{ $q() }}" @if (! $bucket) aria-current="true" @endif><span>الكلّ</span><bdi dir="ltr">{{ $money($s['total']) }}</bdi></a>
        @foreach ($s['buckets'] as $x)<a href="{{ $q(['bucket' => $x['key']]) }}" @if ($bucket === $x['key']) aria-current="true" @endif><span>{{ $x['label'] }}</span><bdi dir="ltr">{{ $money($x['amount']) }}</bdi></a>@endforeach</nav>
    @foreach ($s['gaps'] as $g)<p class="sl-note bad">{{ $g['text'] }}</p>@endforeach
    @if ($s['notes'])<ul class="sl-notes">@foreach ($s['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
</section>
@if ($of)<p class="sl-sum"><span>المعروض: {{ $of }}</span> <a href="{{ $q() }}">عرض الكلّ</a></p>@endif
@if ($rows === null || $rows->isEmpty())
    @include('partials.empty', ['text' => $of ? 'لا شيءَ مفتوحٌ بهذا الشرط في ذلك اليوم.' : ($side === 'receivable' ? 'لا شيءَ مستحقٌّ لنا في ذلك اليوم.' : 'لا شيءَ مستحقٌّ علينا في ذلك اليوم.')])
@elseif ($by === 'parties')
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">الأطراف، الأكبر رصيداً أوّلاً</caption>
    <thead><tr><th scope="col">الطرف</th><th scope="col">الرصيد</th><th scope="col">أقدم استحقاق</th>@foreach (\App\Support\Metrics\Books\Aging::BUCKETS as [$n])<th scope="col">{{ $n }}</th>@endforeach</tr></thead>
    <tbody>@foreach ($rows as $x)<tr><th scope="row"><a href="{{ $q(['party' => $x['key']]) }}">{{ $x['name'] }}</a></th><td class="mono"><b><bdi dir="ltr">{{ $money($x['total']) }}</bdi></b></td>
        <td>{{ $x['oldest_due'] ?? '—' }}<br><small>{{ $x['standing'] }}</small></td>
        @foreach ($x['buckets'] as $v)<td class="mono"><bdi dir="ltr">{{ \Brick\Math\BigDecimal::of($v)->isZero() ? '—' : $money($v) }}</bdi></td>@endforeach</tr>@endforeach</tbody></table></div>
@include('partials.pagination', ['paginator' => $rows])
@else
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">السطور المفتوحة، الأقدم استحقاقاً أوّلاً</caption>
    <thead><tr><th scope="col">القيد</th>@if ($books->names)<th scope="col">الطرف</th>@endif<th scope="col">يوم القيد</th><th scope="col">الاستحقاق</th><th scope="col">المبلغ</th><th scope="col">المتبقّي</th></tr></thead>
    <tbody>@foreach ($rows as $x)<tr><th scope="row"><bdi>{{ $x['name'] }}</bdi></th>@if ($books->names)<td>{{ $x['party'] ?? '—' }}</td>@endif<td>{{ $x['entry_day'] }}</td>
        <td>{{ $x['due_day'] }}@if ($x['days_late'])<br><small>منذ {{ \App\Support\Metrics\DateRange::daysInWords($x['days_late']) }}</small>@endif</td><td class="mono"><bdi dir="ltr">{{ $money($x['amount']) }}</bdi></td><td class="mono"><b><bdi dir="ltr">{{ $money($x['residual']) }}</bdi></b></td></tr>@endforeach</tbody></table></div>
@include('partials.pagination', ['paginator' => $rows])
<p class="sub">السالبُ دفعةٌ أو إشعارٌ لم يُطابَق بفاتورته بعد.@unless ($books->names) أسماءُ الأطراف لا تظهر لحسابك.@endunless</p>
@endif
@endif
@include('companybooks._source', ['of' => [$s]])
@endsection
