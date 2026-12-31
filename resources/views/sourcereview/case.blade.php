@extends('layouts.app')
@section('title', $c['title'])
@section('content')
<div class="lx-head" style="--mh:var(--petrol)"><span class="lx-ico" aria-hidden="true">⚖️</span>
    <div><h2><bdi>{{ $c['title'] }}</bdi></h2><p>{{ $c['kind_label'] }}، {{ $c['source'] }}، {{ $companyName }}@if (! $c['is_of_a_day'])، <bdi dir="ltr">{{ $c['day'] }}</bdi>@endif</p></div><span class="spacer"></span>
    <a class="btn ghost" href="{{ route('sourcereview.index', ['company' => $company, 'tab' => 'cases']) }}">كل ما لا يتفق</a></div>

<section class="sl-change" aria-labelledby="rv-h1">
    @php $isShut = in_array($c['state'], ['settled', 'accepted'], true); @endphp
    <h3 id="rv-h1">@if ($isShut || $c['reason'] !== 'discrepancy' || $c['gap_text'] === null){{ $isShut ? $c['state_label'] : $c['reason_label'] }}@if ($c['gap_text'] !== null): @endif @endif<bdi>{{ $c['gap_text'] }}</bdi></h3>
    @if ($c['accepted_by'] !== null)<p class="sl-note">قبِل {{ $c['accepted_by'] }} الفرق كما هو: {{ $c['why'] }}</p>@endif
    @include('sourcereview._sides', ['c' => $c])
    <ul class="sl-notes">
        @foreach ($c['limits'] as $l)<li>{{ $l }}.</li>@endforeach
        @if ($c['like'] !== null)<li>{{ $c['like'] }}. يدلّ ولا يثبت.</li>@endif
        @if ($c['said'] !== null)<li>حالته عند مصدره: {{ $c['said'] }}.</li>@endif
        @if ($c['due_on'] !== null)<li>آخر يوم كان يُنتظر فيه: <bdi dir="ltr">{{ $c['due_on'] }}</bdi>.</li>@endif
        @foreach ($c['counts'] as $n)<li>{{ $n['label'] }}: {{ $n['value'] }}</li>@endforeach
        <li>{{ $c['closes'] }}</li>
    </ul>
</section>

@if ($c['way'])
<section class="sl-why" aria-labelledby="rv-h2"><header><h3 id="rv-h2">ما الذي بينهما</h3></header>
    <dl class="sl-counts">@if ($c['gross'] !== null)<div><dt>قبل الخصم</dt><dd><bdi>{{ $c['gross'] }}</bdi></dd></div>@endif
        @foreach ($c['way'] as $w)<div><dt>{{ $w['label'] }}</dt><dd><bdi>{{ $w['text'] }}</bdi></dd></div>@endforeach</dl></section>
@endif

@if ($c['is_of_a_day'] && ($c['waiting'] || ! $isShut))
<section class="sl-docs" aria-labelledby="rv-h3"><h3 id="rv-h3" class="rv-h">{{ $c['waiting_all'] === 0 ? 'لم يبقَ من هذا اليوم طلب بلا مقابل' : \App\Support\Platform\Counted::of($c['waiting_all'], 'order') . ' من هذا اليوم بلا مقابل' }}</h3>
    @if (! $c['waiting'])<p class="sub">وجد كل طلب مقابله بعد آخر مطابقة، وتُغلق الحالة في المطابقة التالية.</p>
    @else<div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">الطلب</th><th scope="col">الحالة</th><th scope="col">القيمة</th></tr></thead>
        <tbody>@foreach ($c['waiting'] as $w)<tr><th scope="row"><a href="{{ route('sourcereview.record', ['dataset' => 'orders', 'source' => $w['source'], 'key' => $w['key']]) }}"><bdi>{{ $w['number'] }}</bdi></a></th><td>{{ $w['state'] }}</td><td class="mono"><bdi>{{ $w['total'] }}</bdi></td></tr>@endforeach</tbody></table></div>
        @include('partials.pagination', ['paginator' => $waiting])@endif</section>
@elseif ($c['parts'])
<section class="sl-why" aria-labelledby="rv-h3"><header><h3 id="rv-h3">ما قاله كل مصدر</h3></header>
    <div class="rv-parts">@foreach ($c['parts'] as $p)<div>@include('sourcereview._part')</div>@endforeach</div></section>
@endif

@if ($c['may_accept'] || $c['may_reopen'])
<section class="sl-change" aria-labelledby="rv-h4"><h3 id="rv-h4">{{ $c['may_accept'] ? 'الفرق معروف ومتروك؟' : 'ليس هذا الفرق متروكاً؟' }}</h3>
    <p class="sub">{{ $c['may_accept'] ? 'القبول لا يصحّح رقماً عند أحد. يغلق الحالة ما بقيت مبالغها كما هي، ويُسجَّل باسمك.' : 'تعود الحالة إلى ما ينتظر قراراً، ويُسجَّل ذلك باسمك.' }}</p>
    @error('why')<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror @error('seen')<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror
    <form method="POST" action="{{ $c['may_accept'] ? route('sourcereview.accept', $c['id']) : route('sourcereview.reopen', $c['id']) }}" class="rv-do">@csrf<input type="hidden" name="seen" value="{{ $c['seen'] }}">
        <label>السبب، ويبقى مع القرار <input class="inp" name="why" maxlength="500" value="{{ old('why') }}" required></label>
        <button class="btn p">{{ $c['may_accept'] ? 'اقبل الفرق كما هو' : 'افتح الحالة من جديد' }}</button></form></section>
@endif

<section class="sl-src" aria-labelledby="rv-h5"><h3 id="rv-h5">ما جرى لها</h3>
    <dl>@foreach ($c['steps'] as $s)<div><dt><bdi dir="ltr">{{ $s['at']->format('Y-m-d H:i') }}</bdi></dt><dd>{{ $s['label'] }}@if ($s['by'] !== null)، {{ $s['by'] }}: {{ $s['why'] }}@elseif ($s['what'] !== 'settled')، {{ $s['reason_label'] }}@endif
        @if ($s['expected_text'] !== null || $s['observed_text'] !== null)<small class="sub">{{ $c['sides'][0] }} <bdi>{{ $s['expected_text'] ?? 'لا يُعرف' }}</bdi>، {{ $c['sides'][1] }} <bdi>{{ $s['observed_text'] ?? 'لا شيء بعد' }}</bdi></small>@endif</dd></div>@endforeach</dl></section>
@endsection
