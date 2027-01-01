@extends('layouts.app')
@section('title', 'نصّ ' . $p->name)
@section('content')
@php use App\Support\Insights\Strategy\Entry\Questions; use App\Support\Insights\Strategy\Market\RivalDesk; use App\Support\Money\CurrencyCode; @endphp
<div class="lx-head" style="--mh:var(--azure)"><span class="lx-ico" aria-hidden="true">📄</span><div style="min-width:0;overflow-wrap:anywhere"><h2>{{ $v->title ?: $p->name }}</h2><p>كما قرأناها في <bdi>{{ $v->last_read_at->toDateString() }}</bdi>. <a href="{{ $v->url }}" rel="noopener noreferrer nofollow" target="_blank">افتحها في موقعها</a></p></div><div class="spacer"></div>
    <a class="btn" href="{{ route('market.pages', ['company' => $p->company_id]) }}#p-{{ $p->id }}">الصفحات</a></div>
@if ($mayWrite)<section class="sl-next" id="quote"><h3>اقتبس منها جواباً</h3>
@if (! $markets)<p>لا سوقَ تدرسه هذه الشركة. <a href="{{ route('markets.index', ['company' => $p->company_id]) }}">أضف سوقاً</a> ثم عُد.</p>
@else<p>انسخ الكلام من النص أدناه كما هو. يُحفظ معه الرابط ويوم القراءة.</p>
<form method="POST" action="{{ route('market.pages.act') }}" class="sl-task">@csrf<input type="hidden" name="do" value="quote"><input type="hidden" name="page" value="{{ $p->id }}"><input type="hidden" name="version" value="{{ $v->id }}">
    <label>السوق<select class="inp" name="market" required>@foreach ($markets as $id => $n)<option value="{{ $id }}" @selected(old('market') === $id)>{{ $n }}</option>@endforeach</select></label>
    <label>السؤال<select class="inp" name="question" required><option value="">اختر</option>@foreach (Questions::ALL as $k => $q)@continue(in_array($k, Questions::ONLY_ASSUMED, true))<option value="{{ $k }}" @selected(old('question') === $k)>{{ $q[0] }}</option>@endforeach</select></label>
    <label class="wide">كلام الصفحة<textarea class="inp" name="passage" rows="3" maxlength="600" required>{{ old('passage') }}</textarea></label>
    <details class="wq-more wide" @if (old('number')) open @endif><summary>إن كان الجوابُ رقماً</summary><div class="sl-task">
        <label>الرقم كما في الكلام<input class="inp mono" name="number" inputmode="decimal" value="{{ old('number') }}"></label>
        <label>إلى<input class="inp mono" name="number_to" inputmode="decimal" value="{{ old('number_to') }}"></label>
        <label>العملة إن كان مالاً<select class="inp" name="currency"><option value="">ليس مالاً</option>@foreach (RivalDesk::CURRENCIES as $c)<option value="{{ $c }}" @selected(old('currency') === $c)>{{ CurrencyCode::label($c) }}</option>@endforeach</select></label>
        <label>ماذا يعدّ<input class="inp" name="counts" maxlength="200" value="{{ old('counts') }}"></label>
        <label>عن أيِّ عام<input class="inp mono" name="year" inputmode="numeric" value="{{ old('year') }}"></label></div></details>
    <button class="btn p">احفظ الجواب</button></form>@endif</section>@endif
<section class="sl-src" aria-labelledby="pt"><h3 id="pt">نصُّ الصفحة</h3><p class="sub">كتبه صاحبُ الموقع لا نحن.@if ($v->cut) وهي أطولُ مما نحفظ، فلا يظهر آخرُها.@endif</p>
    <div dir="auto" style="white-space:pre-line;overflow-wrap:anywhere;line-height:1.9">{{ $v->text }}</div></section>
@endsection
