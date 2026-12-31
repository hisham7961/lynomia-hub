@extends('layouts.app')
@section('title', $item['title'])
@section('content')
@php
    $tone = ['high' => 'bad', 'medium' => 'wn', 'low' => ''];
    $word = ['high' => 'عاجلة', 'medium' => 'مهمّة', 'low' => 'للعلم'];
    $c = $change;
@endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">🔎</span><div><h2>{{ $c['title'] ?? $item['title'] }}</h2><p>{{ $companyName }}@if ($c)، {{ $item['title'] }}@endif</p></div>
    <div class="spacer"></div><a class="btn ghost sm" href="{{ route('companychanges.index', ['company' => $company]) }}">ما تغيّر</a>
</div>
@if ($c === null)
<section class="sl-change" aria-labelledby="ch-h0"><h3 id="ch-h0">{{ $item['state'] === 'unknown' ? 'لا يُعرف الآن' : 'لم تعد هذه الملاحظةُ قائمة' }}</h3>
    <p class="sl-note">{{ $item['state'] === 'unknown' || $item['state'] === 'idle' ? $item['reason'] . '.' : 'حُسبت الأرقامُ الآن فلم تُوجد: تغيّر الرقمُ، أو انقضت فترتُه، أو صُحّح السجلُّ في أودو.' }}</p>
    <p class="sub">{{ $item['rule'] }}</p>
</section>
@else
<section class="sl-change" aria-labelledby="ch-h1">
    <h3 id="ch-h1">الأرقام <span class="bdg {{ $tone[$c['severity']] }}">{{ $word[$c['severity']] }}</span></h3>
    <dl class="tc-spec">@foreach ($c['facts'] as $x)<div><dt>{{ $x['label'] }}</dt><dd>@if ($loop->first)<b>@include('companychanges._value')</b>@else @include('companychanges._value')@endif</dd></div>@endforeach</dl>
    <p class="sl-note">{{ $c['body'] }}</p>
    @if ($c['alert'])<p class="sub">نُبّه عليها يوم <bdi dir="ltr">{{ $c['alert']['since'] }}</bdi>@if ($c['alert']['by'])، وأقرّ بها {{ $c['alert']['by'] }} يوم <bdi dir="ltr">{{ $c['alert']['on'] }}</bdi>@endif.</p>@endif
    @if ($c['open'])<p><a class="btn ghost sm" href="{{ $c['open'] }}">{{ $c['open_label'] }}</a></p>@endif
</section>
@if ($behind)
<section class="sl-src" aria-labelledby="ch-h2"><h3 id="ch-h2">بنودُ الشراء وراءها</h3>
    <div class="tblwrap sl-docs"><table class="tbl"><thead><tr><th scope="col">أمرُ الشراء</th><th scope="col">البند</th><th scope="col">اليوم</th><th scope="col">الكميّة</th><th scope="col">سعر الوحدة</th><th scope="col">المبلغ</th></tr></thead>
        <tbody>@foreach ($behind as $l)<tr><th scope="row"><bdi>{{ $l['order'] }}</bdi></th><td>{{ $l['item'] }}</td><td>{{ $l['day'] }}</td><td class="mono"><span><bdi dir="ltr">{{ $l['quantity'] }}</bdi>@if ($l['unit']) <small>{{ $l['unit'] }}</small>@endif</span></td>
            <td class="mono">{{ $fig($l['price'], $l['currency']) }}</td><td class="mono">{{ $fig($l['amount'], $l['currency']) }}</td></tr>@endforeach</tbody></table></div>
    @include('partials.pagination', ['paginator' => $behind])
    <p class="sub">السعرُ والكميّةُ بوحدة البند كما كُتبت في الأمر، والمبلغُ قبل الضريبة.</p>
</section>
@endif
<section class="sl-src" aria-labelledby="ch-h3"><h3 id="ch-h3">من أين هذا الرقم</h3>
    <dl><div><dt>المصدر</dt><dd>{{ $c['source'] }}</dd></div>
        <div><dt>الفترة</dt><dd>@include('companychanges._dates', ['d' => $c['period']])</dd></div>
        @if ($c['against'])<div><dt>يُقاس على</dt><dd>@include('companychanges._dates', ['d' => $c['against']])</dd></div>@endif
        <div><dt>متى يُلاحظ</dt><dd>{{ $item['rule'] }}</dd></div></dl>
    @foreach ($item['notes'] as $n)<p class="sl-note">{{ $n }}</p>@endforeach
</section>
@include('companysales._followup', ['fuWhat' => $group, 'action' => route('companychanges.followup'), 'reject' => route('companychanges.followup.reject'), 'fresh' => 'مهمّةُ مراجعةٍ لما لوحظ في ' . $groupLabel,
    'why' => 'اقترحها الرصدُ لما لوحظ في ' . $groupLabel . '. مهمّةٌ واحدةٌ للمجموعة كلِّها، ولا تُنشأ إلا بقرارك.', 'fuAbout' => 'بلا مبالغ ولا أسماء، لأن المسؤول قد لا يملك رؤيتَها.'])
@endif
@endsection
