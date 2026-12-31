@extends('layouts.app')
@section('title', 'اتفاقات الشركات بينها')
@section('content')
@php use App\Support\Group\{Arrangements, Dealings, Statement}; use App\Support\Money\CurrencyCode; [$a, $b] = Statement::months($from, $to); $say = fn ($x) => $x['amount'] === null ? '—' : Dealings::say($x['amount'], $x['currency']); $tone = ['bad' => 'wn', 'ok' => 'ok', 'note' => 'g']; @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🤝</span><div><h2>اتفاقاتُ الشركات بينها</h2><p>من يقدّم لمن، وبأيِّ أساسِ سعر، وما تقوله الدفاتر.</p></div></div>
@foreach ($errors->all() as $why)<p class="sl-note bad">{{ $why }}</p>@endforeach
@if (count($names) < 2)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'فعّل «اتفاقات الشركات بينها» و«الكيان القانوني» لشركتين على الأقلّ من لوح القدرات.' : 'الاتفاقُ يراه من يصل إلى طرفيه، وليس في ما تصله شركتان فُعّل لهما.'])
@else
<form method="GET" class="sl-ask"><label>الشركة <select class="inp" name="company">@foreach ($names as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label><label>من شهر <input class="inp" type="month" name="from" value="{{ $a }}"></label><label>إلى شهر <input class="inp" type="month" name="to" value="{{ $b }}"></label><button class="btn">اعرض</button></form>

<h3 class="lw-h">الاتفاقات</h3>
@if ($rows->isEmpty())<p class="wq-nil">لا اتفاقَ مكتوباً لها.</p>@else
<div class="tblwrap sl-docs"><table class="tbl"><thead><tr><th scope="col">الاتفاق</th><th scope="col">يقدّم</th><th scope="col">يتلقّى</th><th scope="col">مدّتُه</th><th scope="col">السعر</th><th scope="col">المستند</th>@if ($mayWrite)<th scope="col">غيّر</th>@endif</tr></thead><tbody>
    @foreach ($rows as $x)<tr><th scope="row">{{ $x->title }}<small class="sub cb-l">{{ Arrangements::KINDS[$x->kind] ?? $x->kind }}@if ($x->note). {{ $x->note }}@endif</small></th><td>{{ $names[$x->provider_id] }}</td><td>{{ $names[$x->receiver_id] }}</td>
        <td><div><bdi dir="ltr">{{ $x->from() }}</bdi> @if ($x->to())حتى <bdi dir="ltr">{{ $x->to() }}</bdi>@if ($x->to() < now()->toDateString()) <span class="bdg g">انتهى</span>@endif @if ($x->end_reason)<small class="sub cb-l">{{ $x->end_reason }}</small>@endif @else<small class="sub cb-l">بلا نهايةٍ مكتوبة</small>@endif</div></td>
        <td><div>{{ Arrangements::PRICES[$x->price_kind] ?? $x->price_kind }}@if ($x->amount !== null) <b class="cb-l">@if ($amounts)<bdi dir="ltr">{{ Statement::money($x->amount) }}</bdi> {{ CurrencyCode::label($x->currency) }} {{ Arrangements::PER[$x->per] ?? '' }}@else مبلغٌ محجوبٌ عن دورك@endif</b>@endif<small class="sub cb-l">{{ $x->price_basis }}</small></div></td>
        <td>@if ($x->document_id === null)<span class="bdg wn">بلا مستند</span>@elseif (isset($titles[$x->document_id]))<a href="{{ route('m.show', ['files', $x->document_id]) }}">{{ $titles[$x->document_id] }}</a>@else مستندٌ لا يظهر لحسابك@endif</td>
        @if ($mayWrite)<td><details class="sl-no" @if (old('which') === (string) $x->id) open @endif><summary class="btn ghost sm">غيّر</summary>
            @if ($x->document_id === null && $papers)<form method="POST" action="{{ route('intercompany.act', $x->id) }}" class="sl-task">@csrf<label>مستندُه <select class="inp" name="document" required><option value="">اختر</option>@foreach ($papers as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></label><button class="btn sm" name="do" value="paper">أضفه</button></form>@endif
            <form method="POST" action="{{ route('intercompany.act', $x->id) }}" class="sl-task">@csrf<input type="hidden" name="which" value="{{ $x->id }}"><label>آخرُ يوم <input class="inp" type="date" name="ends" value="{{ old('which') === (string) $x->id ? old('ends') : '' }}"></label><label>السبب <input class="inp" name="reason" maxlength="300" required value="{{ old('which') === (string) $x->id ? old('reason') : '' }}"></label><button class="btn sm" name="do" value="end">أنهِه في ذلك اليوم</button><button class="btn ghost sm" name="do" value="withdraw">كُتب خطأً، اسحبه</button></form></details></td>@endif</tr>@endforeach</tbody></table></div>@endif
@if ($gone->isNotEmpty())<details class="sl-no"><summary class="btn ghost sm">ما سُحب</summary><ul class="wq-acted">@foreach ($gone as $x)<li><span>{{ $x->title }} <small class="sub">{{ $x->withdraw_reason }}</small></span></li>@endforeach</ul></details>@endif

<h3 class="lw-h">في الدفاتر، <bdi dir="ltr">{{ Statement::said($from, $to) }}</bdi></h3>
@if ($books === null)<p class="wq-nil">{{ $no }}.</p>@else
@foreach ($books['notes'] as $c => $why)<p class="sub">{{ $names[$c] }}: {{ implode('. ', $why) }}.</p>@endforeach
@if (! $books['pairs'])<p class="wq-nil">لا تعاملَ معروفاً بينها وبين شركاتكم.</p>@else
<div class="tblwrap sl-docs"><table class="tbl"><thead><tr><th scope="col">بين</th><th scope="col">إيرادُ من يقدّم</th><th scope="col">مصروفُ من يتلقّى</th><th scope="col">باقٍ للمقدِّم</th><th scope="col">ما يُلاحظ</th></tr></thead><tbody>
    @foreach ($books['pairs'] as $p)<tr><th scope="row">{{ $names[$p['provider']] }} ← {{ $names[$p['receiver']] }}<small class="sub cb-l">{{ implode('، ', $p['arrangements']) }}</small></th>
        @foreach (['income', 'expense', 'owed'] as $k)<td>@if ($p[$k])<bdi dir="ltr">{{ $say($p[$k]) }}</bdi>@if ($p[$k]['why'])<small class="sub cb-l">{{ $p[$k]['why'] }}</small>@endif @endif</td>@endforeach
        <td><div>@foreach ($p['says'] as [$t, $w])<span class="bdg {{ $tone[$t] }}">{{ $w }}</span> @endforeach</div></td></tr>@endforeach</tbody></table></div>@endif
@if (! $books['taxes'])<p class="sub">الأرصدةُ بينها لا تُعرض لك: فيها ضريبةٌ محجوبةٌ عن دورك.</p>@endif
<p class="sub">بضاعةٌ دخلت المخزون لا تظهر مصروفاً حتى تُباع، فيختلف الدفتران لذلك.</p>@endif

@if ($contacts)@include('companygroups._contacts', $contacts + ['act' => route('intercompany.contact'), 'mayWrite' => true])
<form method="GET" class="sl-ask"><input type="hidden" name="company" value="{{ $company }}"><label>ابحث في جهات اتصالها <input class="inp" name="q" value="{{ $words }}" maxlength="80"></label><button class="btn">ابحث</button></form>@endif

@if ($mayWrite)<section class="sl-next" aria-labelledby="ic-n"><h3 id="ic-n">اكتب اتفاقاً</h3><form method="POST" action="{{ route('intercompany.store') }}" class="sl-task">@csrf
    @foreach (['provider' => 'من يقدّم', 'receiver' => 'من يتلقّى'] as $k => $l)<label>{{ $l }} <select class="inp" name="{{ $k }}" required><option value="">اختر</option>@foreach ($names as $id => $n)<option value="{{ $id }}" @selected(old($k) === $id)>{{ $n }}</option>@endforeach</select></label>@endforeach
    <label>ماذا؟ <select class="inp" name="kind" required><option value="">اختر</option>@foreach (Arrangements::KINDS as $k => $n)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $n }}</option>@endforeach</select></label>
    <label class="wide">الاتفاق <input class="inp" name="title" maxlength="200" required value="{{ old('title') }}"></label>
    <label>أوّلُ يوم <input class="inp" type="date" name="starts" required value="{{ old('starts') }}"></label><label>آخرُ يوم، إن حُدِّد <input class="inp" type="date" name="ends" value="{{ old('which') ? '' : old('ends') }}"></label>
    <label>أساسُ السعر <select class="inp" name="price_kind" required><option value="">اختر</option>@foreach (Arrangements::PRICES as $k => $n)<option value="{{ $k }}" @selected(old('price_kind') === $k)>{{ $n }}</option>@endforeach</select></label>
    <label class="wide">كيف حُدِّد؟ <textarea class="inp" name="price_basis" rows="2" maxlength="500" required>{{ old('price_basis') }}</textarea></label>
    @if ($amounts)<label>مبلغُه، إن كان ثابتاً <input class="inp" name="amount" inputmode="decimal" dir="ltr" value="{{ old('amount') }}"></label><label>العملة <input class="inp" name="currency" maxlength="10" dir="ltr" placeholder="KWD" value="{{ old('currency') }}"></label><label>يُدفع <select class="inp" name="per"><option value="">—</option>@foreach (Arrangements::PER as $k => $n)<option value="{{ $k }}" @selected(old('per') === $k)>{{ $n }}</option>@endforeach</select></label>@endif
    @if ($papers)<label>مستندُه <select class="inp" name="document"><option value="">يُضاف لاحقاً</option>@foreach ($papers as $id => $n)<option value="{{ $id }}" @selected(old('document') === $id)>{{ $n }}</option>@endforeach</select></label>@endif
    <label class="wide">ملاحظة <textarea class="inp" name="note" rows="2" maxlength="1000">{{ old('note') }}</textarea></label><button class="btn p">اكتب الاتفاق</button></form></section>@endif
<ul class="sl-notes"><li>يُسجَّل هنا كيف حُدِّد السعر، ولا يُحكم عليه: مراجعتُه لمختصٍّ في كلِّ بلد.</li></ul>
@endif
@endsection
