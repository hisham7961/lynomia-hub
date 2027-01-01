@extends('layouts.app')
@section('title', $s['campaign']['name'])
@section('content')
@php $c = $s['campaign']; $act = route('marketing.act'); $company = $c['company']; @endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('posts')['color'] }}"><span class="lx-ico">📣</span><div><h2>{{ $c['name'] }}</h2><p class="sub">@if ($c['place']){{ $c['place'] }}، @endif من <bdi dir="ltr">{{ $c['starts_on'] }}</bdi>@if ($c['ends_on']) إلى <bdi dir="ltr">{{ $c['ends_on'] }}</bdi>@endif</p></div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('marketing.index', ['company' => $company]) }}">كلُّ الحملات</a></div>
@if ($errors->any())<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
<section class="sl-next" aria-labelledby="mk-r"><h3 id="mk-r">{{ $c['return'] ? 'عاد ' : 'العائدُ لا يُحسب' }}@if ($c['return'])<bdi dir="ltr">{{ $c['return'] }}</bdi> مقابل كلِّ 1 صُرف@endif</h3>
    @if ($c['goal'])<p>{{ $c['goal'] }}</p>@endif
    <ul class="tr-l"><li><span>الكلفة@if ($c['planned_text'])<small>الميزانيّة <bdi dir="ltr">{{ $c['planned_text'] }}</bdi>@if ($c['over_text'])، وزادت <bdi dir="ltr">{{ $c['over_text'] }}</bdi>@endif</small>@endif</span><b>@if ($c['cost_text'])<bdi dir="ltr">{{ $c['cost_text'] }}</bdi>@else غيرُ معروفة @endif</b></li>
        <li><span>المبيعاتُ المربوطةُ بها</span><b>@if ($c['sales_text'])<bdi dir="ltr">{{ $c['sales_text'] }}</bdi>@else غيرُ معروفة @endif</b></li>
        @if ($c['left_text'])<li><span>ما بقي بعد الكلفة<small>قبل كلفة البضاعة</small></span><b><bdi dir="ltr">{{ $c['left_text'] }}</bdi></b></li>@endif</ul>
    @foreach ($c['notes'] as $n)<p class="sl-note">{{ $n }}.</p>@endforeach
</section>
<section class="wq-box" aria-labelledby="mk-c"><h4 id="mk-c">كلفةٌ كُتبت عليها</h4>
@if ($s['costs'])<ul class="tr-l">@foreach ($s['costs'] as $x)<li><span>{{ $x['note'] }}<small><bdi dir="ltr">{{ $x['day'] }}</bdi></small></span><b><bdi dir="ltr">{{ $x['amount_text'] }}</bdi></b>@if ($s['may'])<form method="POST" action="{{ $act }}">@csrf<input type="hidden" name="id" value="{{ $c['id'] }}"><input type="hidden" name="cost" value="{{ $x['id'] }}"><button class="btn ghost sm" name="do" value="uncost" aria-label="أزل كلفة {{ $x['note'] }}">أزلها</button></form>@endif</li>@endforeach</ul>
@else<p class="wq-nil">لم تُكتب عليها كلفة.</p>@endif
@if ($s['may'])<form method="POST" action="{{ $act }}" class="wq-invite">@csrf<input type="hidden" name="id" value="{{ $c['id'] }}">
    <label>يومُ الصرف<input class="inp" type="date" name="spent_on" required value="{{ hub_str(old('spent_on')) }}"></label><label>المبلغُ قبل الضريبة، {{ $c['currency'] }}<input class="inp" name="amount" inputmode="decimal" maxlength="20" required value="{{ hub_str(old('amount')) }}"></label>
    <label>علامَ ومن أين عُرف<input class="inp" name="note" maxlength="300" required value="{{ hub_str(old('note')) }}" placeholder="كشفُ حساب الإعلان، ديسمبر"></label><button class="btn" name="do" value="cost">اكتب الكلفة</button></form>@endif
</section>
<section class="wq-box" aria-labelledby="mk-i"><h4 id="mk-i">فواتيرُ مربوطةٌ بها</h4>
@if ($s['links'])<ul class="tr-l">@foreach ($s['links'] as $l)<li><span>@if ($l['doc'])@if ($l['doc']['url'])<a href="{{ $l['doc']['url'] }}"><bdi>{{ $l['doc']['no'] }}</bdi></a>@else<bdi>{{ $l['doc']['no'] }}</bdi>@endif @else فاتورةٌ لا تظهر لحسابك @endif<small>{{ $l['side'] === 'cost' ? 'من كلفتها' : 'من مبيعاتها' }}@if ($l['doc']['day'] ?? null)، <bdi dir="ltr">{{ $l['doc']['day'] }}</bdi>@endif @if ($l['void']). لا تُحسب: {{ $l['void'] }}@endif</small></span>
    <b>@if ($l['doc'])<bdi dir="ltr">{{ $l['doc']['total'] }}</bdi>@endif</b>@if ($s['may'] && $s['reads_invoices'] && $l['doc'])<form method="POST" action="{{ $act }}">@csrf<input type="hidden" name="id" value="{{ $c['id'] }}"><input type="hidden" name="link" value="{{ $l['id'] }}"><button class="btn ghost sm" name="do" value="unlink">فُكّ الربط</button></form>@endif</li>@endforeach</ul>
@else<p class="wq-nil">لم تُربط بها فاتورة.</p>@endif
@if ($no !== '' || $s['offered_is_cut'])<form method="GET" class="wq-invite"><label>تُعرض أحدثُ {{ \App\Support\Marketing\CampaignMoney::OFFERED }} فاتورة. ابحث عن غيرها برقمها<input class="inp" name="no" maxlength="60" value="{{ $no }}"></label><button class="btn">ابحث</button></form>@if ($no !== '' && ! $s['offered']['cost'] && ! $s['offered']['sale'])<p class="wq-nil">لا فاتورةَ بهذا الرقم تصلح للربط.</p>@endif @endif
@foreach (['sale' => 'فاتورةُ مبيعاتٍ جاءت منها', 'cost' => 'فاتورةُ مشترياتٍ من كلفتها'] as $side => $label)
@if ($s['offered'][$side])<form method="POST" action="{{ $act }}" class="wq-invite">@csrf<input type="hidden" name="id" value="{{ $c['id'] }}"><input type="hidden" name="side" value="{{ $side }}">
    <label>{{ $label }}<select class="inp" name="document" required><option value="">اختر</option>@foreach ($s['offered'][$side] as $d)<option value="{{ $d['id'] }}">{{ $d['no'] }}، {{ $d['total'] }}@if ($d['day'])، {{ $d['day'] }}@endif</option>@endforeach</select></label><button class="btn" name="do" value="link">اربط</button></form>@endif
@endforeach
</section>
@if ($s['experiments'])<section class="wq-box" aria-labelledby="mk-x"><h4 id="mk-x">تجاربُها</h4>@include('marketing._experiments', ['rows' => $s['experiments']])</section>@endif
@if ($s['may'])<details class="wq-more" @if (old('do') === 'campaign') open @endif><summary>عدّل الحملة</summary>@include('marketing._campaign_form')</details>@endif
<ul class="sl-notes"><li>المبيعاتُ فواتيرُ ربطها إنسانٌ بالحملة. لا تُنسب إليها وحدَها، ولا تُعدَّل فاتورة.</li></ul>
@endsection
