@extends('layouts.app')
@section('title', 'أرصدة الإقفال')
@section('content')
@php $mono = fn ($v) => '<span class="mono">' . e(\App\Support\Money\Figure::of(\App\Support\Money\Money::of($v, (string) $p['currency']))) . '</span>'; @endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('entries')['color'] }}"><span class="lx-ico">🔒</span><div><h2>أرصدة الإقفال حتى <bdi dir="ltr">{{ $p['through'] }}</bdi></h2><p>{{ $name }}، النسخة {{ $p['number'] }}، حُفظت <bdi dir="ltr">{{ \Illuminate\Support\Carbon::parse($p['taken_at'])->format('Y-m-d H:i') }}</bdi></p></div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('closing.index', ['company' => $company]) }}">إقفال الفترات</a></div>
@if ($p['stop'])<p class="sl-note bad">{{ $p['stop'] }}.</p>
@else
@unless ($p['intact'])<p class="sl-note bad" role="alert">سطورُ هذه النسخة ليست كما حُفظت. لا يُعتمد عليها.</p>@endunless
@if (! \App\Support\Money\Money::of($p['off_by'], (string) $p['currency'])->isZero())<p class="sl-note bad" role="alert">{{ $p['note'] }}</p>@endif
@if ($p['differs'] === null)<p class="sl-note bad">لا يُعرف ما يقوله أودو الآن: {{ $p['now'] }}.</p>
@elseif ($p['differs'] === [])<p class="sl-sum"><span>أودو يقول اليومَ ما أُقفلت عليه:</span> <b>{{ \App\Support\Platform\Counted::of($p['accounts'], 'account') }}</b> <span>بلا فرق.</span></p>
@else
<p class="sl-sum"><b>{{ \App\Support\Platform\Counted::of(count($p['differs']), 'account') }}</b> <span>تبدّل رصيدُه في أودو بعد الإقفال. راجعها في أودو، وهذه النسخةُ تبقى كما وُقّعت.</span></p>
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">ما تبدّل بعد الإقفال</caption><thead><tr><th scope="col">الحساب</th><th scope="col">عند الإقفال ({{ \App\Support\Money\CurrencyCode::label($p['currency']) }})</th><th scope="col">في أودو الآن</th><th scope="col">الفرق</th></tr></thead>
    <tbody>@foreach ($p['differs'] as $d)<tr><th scope="row"><a href="{{ route('companybooks.lines', ['company' => $company] + $d['open']) }}">@if ($d['code'])<span class="mono">{{ $d['code'] }}</span> @endif{{ $d['name'] }}</a></th><td>{!! $mono($d['kept']) !!}</td><td>{!! $mono($d['now']) !!}</td><td>{!! $mono($d['difference']) !!}</td></tr>@endforeach</tbody></table></div>
@endif
@foreach ($p['unmeasured'] as $x)<p class="sl-note">رُبطت «{{ $x }}» بعد الإقفال ولم تُقَس يومَه، فأرصدتُها ليست في المقارنة.</p>@endforeach
@if ($p['before'])<p class="sl-note">{{ $p['before']['count'] === 0 ? 'كالنسخة ' . $p['before']['number'] . ' التي قبلها.' : 'بينها وبين النسخة ' . $p['before']['number'] . ' اختلف رصيدُ ' . \App\Support\Platform\Counted::of($p['before']['count'], 'account') . '.' }}{{ $p['before_partial'] ? ' ولم تُقابَل شركةٌ قيست في إحداهما وحدَها.' : '' }}</p>@endif
<details class="sl-no"><summary class="btn ghost">كلُّ الأرصدة المحفوظة</summary>
    <div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">الأرصدةُ يومَ الإقفال</caption><thead><tr><th scope="col">الحساب</th><th scope="col">نوعُه</th><th scope="col">الرصيد</th></tr></thead>
        <tbody>@foreach ($p['kept'] as $k)<tr><th scope="row">@if ($k['code'])<span class="mono">{{ $k['code'] }}</span> @endif{{ $k['name'] }}</th><td>{{ $k['kind'] }}</td><td>{!! $mono($k['amount']) !!}</td></tr>@endforeach</tbody></table></div></details>
<ul class="sl-notes"><li>الرصيدُ مدينٌ ناقص دائن من أوّل قيدٍ حتى ذلك اليوم، فالدائنُ سالب. وحسابٌ رصيدُه صفرٌ لا يُحفظ.</li>@if ($p['note'])<li>قيل حين حُفظت: {{ $p['note'] }}</li>@endif</ul>
@endif
@endsection
