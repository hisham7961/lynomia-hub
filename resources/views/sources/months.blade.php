@extends('layouts.app')
@section('title', 'المطابقة مع أودو')
@section('content')
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🔎</span><div><h2>المطابقة مع أودو</h2><p>{{ $m === null ? 'رقمٌ واحدٌ من الجانبين' : $m['label'] . '، ' . $companies[$pick] }}</p></div>
    <div class="spacer"></div><a class="btn ghost sm" href="{{ route('sources.quality', array_filter(['company' => $pick])) }}">جودة المصادر</a>
</div>
@if ($m === null)
    @include('partials.empty', ['art' => 'locked', 'text' => 'لا رقمَ مستوردٌ يُقرأ لحسابك بعد.'])
@else
<form method="GET" action="{{ route('sources.months') }}" class="sl-ask" aria-label="اختيار الشركة والرقم">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $pick)>{{ $n }}</option>@endforeach</select></label>
    <label>الرقم <select class="inp" name="figure" data-submit-on-change>@foreach ($figures as $k => $n)<option value="{{ $k }}" @selected($k === $figure)>{{ $n }}</option>@endforeach</select></label>
    <button class="btn">عرض</button>
</form>
@if ($m['rows'] === [])
    @include('partials.empty', ['text' => 'لم يُقارَن هذا الرقمُ بعد. المطابقةُ مرّةً كلَّ يوم، بعد أن يكتمل أوّلُ استيراد.'])
@else
@php
    [$same, $odd] = collect($m['rows'])->partition(fn ($r) => $r['plain'] && ! $m['now'])->all();
    $off = $odd->where('state', 'differs')->pluck('day')->unique()->count();
    $all = collect($m['rows'])->pluck('day')->unique()->count();
    $curs = collect($m['rows'])->pluck('currency')->unique();
    $cur = fn ($c) => $c === null ? '' : ($c === '؟' ? 'بلا عملة' : \App\Support\Money\CurrencyCode::label($c));
    $when = fn ($r) => $m['now'] ? $r['day'] : substr($r['day'], 0, 7);
@endphp
<p class="sl-sum"><b>@if ($off){{ $m['now'] ? 'لا يطابق أودو' : 'لا يطابق أودو في ' . $months($off) }}@else لا فرقَ حقيقيّ @endif</b>
    @if (! $m['now'])<span>من {{ $all }} قورنت، آخرُها <bdi dir="ltr">{{ substr($m['rows'][0]['day'], 0, 7) }}</bdi></span>@endif
    @if ($curs->count() === 1 && $curs->first())<span>بعملة {{ $cur($curs->first()) }}</span>@endif</p>
<div class="sl-docs">
@if ($odd->isNotEmpty())
<div class="tblwrap"><table class="tbl"><caption class="vh">{{ $m['label'] }}: ما في أودو وما عندنا</caption>
    <thead><tr><th scope="col">{{ $m['now'] ? 'اليوم' : 'الشهر' }}</th><th scope="col">في أودو</th><th scope="col">عندنا</th><th scope="col">الفرق</th><th scope="col">الحال</th><th scope="col">السجلات</th></tr></thead>
    <tbody>@foreach ($odd as $r)<tr>
        <th scope="row"><bdi dir="ltr">{{ $when($r) }}</bdi>@if ($curs->count() > 1)<br><small>{{ $cur($r['currency']) }}</small>@endif</th>
        <td class="mono"><bdi dir="ltr">{{ $money($r['source']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($r['mirror']) }}</bdi></td>
        <td class="mono"><bdi dir="ltr">{{ $money($r['diff'], true) }}</bdi></td>
        <td><span><span class="bdg {{ ['agrees' => 'ok', 'differs' => 'bad', 'moved' => 'wn'][$r['state']] ?? '' }}">{{ ['agrees' => 'مطابق', 'differs' => 'مختلف', 'moved' => 'تبدّل بعد الاستيراد'][$r['state']] ?? 'لم يُقابَل' }}</span>@unless ($r['plain'] || $r['state'] === 'moved')<br><small>{{ $r['text'] }}</small>@endunless</span></td>
        <td class="mono"><span>{{ $r['records'][0] ?? '—' }} في أودو، {{ $r['records'][1] ?? '—' }} عندنا</span></td></tr>@endforeach</tbody></table></div>
@endif
@if ($same->isNotEmpty())
@if ($odd->isNotEmpty())<details class="sl-table"><summary>ما طابق: {{ $same->pluck('day')->unique()->count() }}</summary>@endif
<div class="tblwrap"><table class="tbl"><caption class="vh">{{ $m['label'] }}: ما طابق</caption>
    <thead><tr><th scope="col">الشهر</th><th scope="col">في أودو وعندنا</th><th scope="col">السجلات</th></tr></thead>
    <tbody>@foreach ($same as $r)<tr><th scope="row"><bdi dir="ltr">{{ $when($r) }}</bdi>@if ($curs->count() > 1)<br><small>{{ $cur($r['currency']) }}</small>@endif</th>
        <td class="mono"><bdi dir="ltr">{{ $money($r['source']) }}</bdi></td><td class="mono">{{ $r['records'][0] ?? '—' }}</td></tr>@endforeach</tbody></table></div>
@if ($odd->isNotEmpty())</details>@endif
@endif
</div>
@endif
<p class="tc-none">الفرقُ = عندنا ناقص أودو. @if ($m['now'])لا يحفظ أودو تاريخاً لهذا الرقم، فالجانبان كما هما ساعةَ المقارنة. @else والسجلاتُ عددُ ما قورن في الشهر كلِّه. وما تبدّل في أودو بعد آخر استيرادٍ ليس خطأً، ويلحقه الاستيرادُ التالي. @endif لا يُصحَّح شيءٌ من هنا: ما اختلف يُراجَع في أودو.</p>
@endif
@endsection
