@extends('layouts.app')
@section('title', 'تقييم الموردين')
@section('content')
@php $t = $d['totals']; $top = max(1, (float) collect($d['rows'])->max('spend')); @endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('suppliers')['color'] }}">
    <span class="lx-ico">🏅</span><div><h2>تقييم الموردين</h2><p><b>{{ number_format($t['suppliers']) }}</b> مورد، أنفقنا معهم <b>{{ number_format($t['spend'], 1) }}</b>، و<b class="{{ $t['atRisk'] ? 'txt-bad' : '' }}">{{ $t['atRisk'] }}</b> دون ٥٠، و<b>{{ $t['noHistory'] }}</b> بلا تسليم بعد</p></div>
    <div class="spacer"></div><a class="btn ghost sm" href="{{ route('supplierscores', ['fresh' => 1]) }}">تحديث</a>
</div>
<ol class="wq-sup">
@forelse ($d['rows'] as $r)
    @php $g = $r['score'] === null ? 'unk' : ($r['score'] >= 75 ? 'ok' : ($r['score'] >= 50 ? 'wn' : 'bad')); @endphp
    <li class="{{ $g }}">
        <div class="wq-medal" style="--v:{{ (int) $r['score'] }}"><b>{{ $r['score'] ?? '—' }}</b></div>
        <div class="wq-who"><a href="{{ route('m.show', ['suppliers', $r['id']]) }}">{{ $r['name'] }}</a><small>{{ $r['cat'] ?: '—' }}@if ($r['stars'])، <span aria-label="تقييمك {{ $r['stars'] }} من ٥">{{ str_repeat('★', $r['stars']) }}</span>@endif @if ($r['score'] === null)، بلا سجل@endif</small></div>
        <div class="wq-spend"><i style="--w:{{ round($r['spend'] / $top * 100) }}%"></i><small>أنفقنا {{ number_format($r['spend'], 1) }}</small></div>
        <dl><div><dt>أوامر</dt><dd><a href="{{ route('m.index', ['purchases', 'f' => ['supplierId' => $r['id']]]) }}">{{ $r['orders'] }}</a></dd></div>
            <div><dt>مستلمة</dt><dd>{{ $r['received'] }}</dd></div>
            <div><dt>في موعدها</dt><dd>@if ($r['onTimeRate'] === null)لا مواعيد@else{{ $r['onTimeRate'] }}٪ <small>من {{ $r['onTimeBase'] }}</small>@endif</dd></div>
            <div class="{{ $r['returned'] ? 'late' : '' }}"><dt>مرتجعات</dt><dd>{{ $r['returned'] ?: '—' }}</dd></div>
            <div><dt>مفتوحة</dt><dd>{{ $r['open'] ?: '—' }}</dd></div>
            <div class="{{ $r['unpaid'] ? 'soon' : '' }}"><dt>غير مسدَّد</dt><dd>{{ $r['unpaid'] ?: '—' }}</dd></div></dl>
    </li>
@empty<li class="z">لا موردين مسجَّلين</li>@endforelse
</ol>
<details class="wq-panel"><summary>كيف تُحسب الدرجة؟</summary><div class="wq-pb"><p class="wq-nil">الدرجة من ١٠٠ = الالتزام بالموعد ×٦٠٪ + (١ − نسبة المرتجعات) ×٤٠٪. نسبة المرتجعات من الأوامر المسلَّمة فعلاً، ولا درجة لمن لم يُسلَّم منه شيء بعد. الإلغاء لا يُحتسب ضد المورد.<br>
    الالتزام بالموعد تقدير لا قياس: لا يوجد عمود تاريخ استلام صريح، فنقارن آخر تحديثٍ للأمر المستلم بموعد تسليمه، وأي حفظٍ لاحق (فوترة أو دفع) قد يقلب أمراً في موعده إلى متأخر.<br>
    النجوم من حقل «التقييم» في ملف المورد: رأيك أنت، مستقلٌّ عن الأرقام.</p></div></details>
@endsection
