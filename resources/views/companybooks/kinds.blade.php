@extends('layouts.app')
@section('title', 'تصنيف الحسابات')
@section('content')
@include('companybooks._head', ['title' => 'تصنيف الحسابات', 'sub' => 'فيمَ صُرف كلُّ حساب، وممَّ جاء. يقوله إنسان، ولا يُكتب شيءٌ في أودو', 'ask' => false, 'f' => ['period' => ''], 'back' => route('companybooks.index', array_filter(['company' => $pick]))])
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ تصنيفُ حساباتها بعد. فعّل «تصنيف حسابات الدفاتر» لها، ويلزمه «دفاتر أودو المستوردة».' : 'لم يُفعَّل تصنيفُ الحسابات لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@php $u = fn (string $s) => route('companybooks.kinds', ['company' => $pick, 'side' => $s]); $sides = \App\Support\Metrics\Books\Kinds\KindList::SIDES; @endphp
<form method="GET" action="{{ route('companybooks.kinds') }}" class="sl-ask" aria-label="اختيار الشركة"><input type="hidden" name="side" value="{{ $side }}">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $pick)>{{ $n }}</option>@endforeach</select></label><button class="btn">عرض</button></form>
<nav class="tabs" aria-label="الجانب">@foreach (['expense' => 'المصروفات', 'income' => 'الإيرادات'] as $k => $n)<a class="tab {{ $k === $side ? 'on' : '' }}" @if ($k === $side) aria-current="page" @endif href="{{ $u($k) }}">{{ $n }}</a>@endforeach</nav>
@if ($a['stop'])<p class="sl-note bad">{{ $a['stop'] }}.</p>
@elseif (! $a['rows'])
    @include('partials.empty', ['text' => 'لا حسابَ من هذا الجانب تحرّك في آخر اثني عشر شهراً.'])
@else
<p class="sl-sum">@if ($a['waiting'])<b>{{ \App\Support\Platform\Counted::of($a['waiting'], 'account') }}</b> <span>بلا تصنيف</span>@else<span>كلُّ الحسابات مصنَّفة.</span>@endif <a href="{{ route('companybooks.statement', ['kind' => $side . '_kinds', 'company' => $pick]) }}">افتح «{{ $sides[$side][1] }}»</a></p>
@unless ($may)<p class="sl-note">التصنيفُ لمن يملك تحريرَ القيود في Hub.</p>@endunless
<div class="tblwrap sl-docs"><table class="tbl bk-kinds"><caption class="vh">الحسابات، غيرُ المصنَّف أوّلاً</caption>
    <thead><tr><th scope="col">الحساب</th><th scope="col">آخر ١٢ شهراً @if ($cur)({{ $cur }})@endif</th><th scope="col">النوع</th></tr></thead>
    <tbody>@foreach ($a['rows'] as $i => $x)<tr>
        <th scope="row">@if ($x['code'])<span class="mono">{{ $x['code'] }}</span> @endif{{ $x['name'] }}</th><td class="mono">{{ $fig($x['amount']) }}</td>
        <td>
            @if ($x['kind'])<b>{{ $x['kind_label'] }}</b> <small class="sub">{{ $x['by'] === 'stated' ? 'من نوع الحساب في أودو' : $x['person'] . '، ' . substr((string) $x['at'], 0, 10) }}</small>@if ($x['note'])<small class="sub">{{ $x['note'] }}</small>@endif
            @else<span class="bdg wn">غير مصنَّف</span>@endif
            @if ($s = $x['suggestion'])<small class="sub">نقترح «{{ $s['label'] }}»: {{ $s['why'] }}.</small>@endif
            @if ($may)
            @if ($s)<form method="POST" action="{{ route('companybooks.kinds.give') }}" class="bk-yes">@csrf<input type="hidden" name="company" value="{{ $pick }}"><input type="hidden" name="account" value="{{ $x['key'] }}"><input type="hidden" name="seen" value=""><button class="btn sm" name="kind" value="{{ $s['kind'] }}">اقبل «{{ $s['label'] }}»</button></form>@endif
            <details class="bk-say" @if (! $x['kind'] && ! $s && $a['waiting'] <= 3) open @endif><summary>{{ $x['kind'] ? 'غيّره' : ($s ? 'اختر غيرَه' : 'صنّفه') }}</summary>
                <form method="POST" action="{{ route('companybooks.kinds.give') }}">@csrf<input type="hidden" name="company" value="{{ $pick }}"><input type="hidden" name="account" value="{{ $x['key'] }}"><input type="hidden" name="seen" value="{{ $x['by'] === 'given' ? $x['kind'] : '' }}">
                    <label><span class="vh">نوعُ {{ $x['name'] }}</span><select class="inp" name="kind"><option value="">{{ $x['by'] === 'given' ? 'امحُ تصنيفَه' : 'اختر النوع' }}</option>@foreach ($names as $k => $n)<option value="{{ $k }}" @selected($k === $x['kind'])>{{ $n }}</option>@endforeach</select></label>
                    <label><span class="vh">ملاحظة</span><input class="inp" name="note" maxlength="{{ \App\Support\Insights\Books\Kinds\AccountSorting::NOTE_MAX }}" placeholder="ملاحظة، إن شئت" value="{{ $x['note'] }}"></label>
                    <button class="btn sm">احفظ</button></form></details>
            @endif</td></tr>@endforeach</tbody></table></div>
<section class="sl-src" aria-labelledby="bk-h"><h3 id="bk-h">ما يدخل في كلِّ نوع</h3>
    <dl>@foreach ($names as $k => $n)<div><dt>{{ $n }}</dt><dd>{{ $means[$k] }}.</dd></div>@endforeach</dl>
    <p class="tc-none">المبالغُ من {{ $a['period']['from'] }} إلى {{ $a['period']['to'] }}، من القيود المرحّلة. وحسابٌ لم يتحرّك فيها لا يُعرض حتى يتحرّك.@if ($side === 'expense') وتكلفةُ المبيعات قسمٌ وحدَه في قائمة الدخل بنوعها في أودو، فلا تُصنَّف هنا.@endif</p></section>
@endif
@if ($a['notes'])<ul class="sl-notes">@foreach ($a['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
@endif
@endsection
