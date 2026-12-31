@extends('layouts.app')
@section('title', 'الحملات والتجارب')
@section('content')
<div class="lx-head" style="--mh:{{ hub_mod_look('posts')['color'] }}"><span class="lx-ico">📣</span><div><h2>الحملات والتجارب</h2></div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('m.index', 'posts') }}">المنشورات</a></div>
@if ($errors->any())<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لم تُفعَّل الحملاتُ لشركةٍ بعد. فعّل «الحملات والتجارب» للشركة من لوح القدرات.' : 'لم تُفعَّل الحملاتُ لشركةٍ تصلها.'])
@else
@if (count($companies) > 1)<form method="GET" action="{{ route('marketing.index') }}" class="sl-ask" aria-label="اختيار الشركة"><label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label><noscript><button class="btn">اعرض</button></noscript></form>@endif
@if ($s['campaigns'])
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">الحملات</caption><thead><tr><th scope="col">الحملة</th><th scope="col">كلفتُها</th><th scope="col">مبيعاتُها</th><th scope="col">عائدُها</th></tr></thead>
    <tbody>@foreach ($s['campaigns'] as $x)<tr><th scope="row"><a href="{{ route('marketing.campaign', $x['id']) }}">{{ $x['name'] }}</a><small class="sub">@if ($x['place']){{ $x['place'] }}، @endif<bdi dir="ltr">{{ $x['starts_on'] }}</bdi></small></th>
        <td><div>@if ($x['cost_text'])<bdi dir="ltr">{{ $x['cost_text'] }}</bdi>@else<span class="sub">غيرُ معروفة</span>@endif @if ($x['over_text'])<small class="sub">فوق ميزانيّتها <bdi dir="ltr">{{ $x['over_text'] }}</bdi></small>@endif</div></td>
        <td><div>@if ($x['sales_text'])<bdi dir="ltr">{{ $x['sales_text'] }}</bdi>@else<span class="sub">غيرُ معروفة</span>@endif</div></td>
        <td><div>@if ($x['return'])<b><bdi dir="ltr">{{ $x['return'] }}×</bdi></b>@else<span class="sub">لا يُحسب</span>@endif @if ($x['notes'])<small class="sub">{{ implode('. ', $x['notes']) }}</small>@endif</div></td></tr>@endforeach</tbody></table></div>
@elseif (! $s['experiments'])
    @include('partials.empty', ['art' => 'docs', 'text' => 'لا حملاتٍ ولا تجاربَ مكتوبةً لـ' . $companies[$company] . '.'])
@endif
@if ($s['experiments'])<section class="sl-next" aria-labelledby="mk-e"><h3 id="mk-e">التجارب</h3>@include('marketing._experiments', ['rows' => $s['experiments']])</section>@endif
@if ($s['pages'] > 1)<nav class="mk-n" aria-label="الصفحات">@if ($s['page'] > 1)<a class="btn ghost sm" href="{{ route('marketing.index', ['company' => $company, 'page' => $s['page'] - 1]) }}">السابقة</a>@endif <span>{{ $s['page'] }} من {{ $s['pages'] }}</span> @if ($s['page'] < $s['pages'])<a class="btn ghost sm" href="{{ route('marketing.index', ['company' => $company, 'page' => $s['page'] + 1]) }}">التالية</a>@endif</nav>@endif
@if ($s['may'])
<details class="wq-more" @if (old('do') === 'campaign') open @endif><summary>حملةٌ جديدة</summary>@include('marketing._campaign_form')</details>
<details class="wq-more" @if (old('do') === 'plan') open @endif><summary>تجربةٌ جديدة</summary>@include('marketing._plan_form')</details>
@endif
@endif
@endsection
