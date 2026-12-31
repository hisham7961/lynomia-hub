@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'تقييم الموردين')
@section('content')
@php
    $t = $d['totals']; $see = $d['see']; $mask = FieldMask::TEXT;
    $top = max(1, (float) collect($d['rows'])->max('spend'));
    // كلُّ عملةٍ وحدَها حين لا يكفي سعرٌ مسجَّلٌ لجمعها
    $sum = fn ($spend, $money) => $spend !== null || ! $money ? number_format((float) $spend, 1) . ' ' . $d['cur'] : implode(' و', array_map(fn ($c, $v) => number_format($v, 1) . ' ' . $c, array_keys($money), $money));
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('suppliers')['color'] }}">
    <span class="lx-ico">🏅</span><div><h2>تقييم الموردين</h2><p><b>{{ number_format($t['suppliers']) }}</b> مورد@if ($see['buys'])، أنفقنا معهم <b>{{ $see['spend'] ? $sum($t['spend'], $t['money']) : $mask }}</b>@if ($d['converted']) (محوَّلاً بأسعار الصرف المسجَّلة)@endif،@if ($see['time']) و<b class="{{ $t['atRisk'] ? 'txt-bad' : '' }}">{{ $t['atRisk'] }}</b> دون ٥٠، و<b>{{ $t['noHistory'] }}</b> بلا تسليم بعد@else ودرجاتُهم: {{ $mask }}@endif @endif</p></div>
    <div class="spacer"></div><a class="btn ghost sm" href="{{ route('supplierscores', ['fresh' => 1]) }}">تحديث</a>
</div>
@unless ($see['buys'])<p class="wq-say">الدرجاتُ والإنفاقُ من سجل المشتريات، وليست رؤيتُه من صلاحيات دورك.</p>@endunless
<ol class="wq-sup">
@forelse ($d['rows'] as $r)
    @php $g = $r['score'] === null ? 'unk' : ($r['score'] >= 75 ? 'ok' : ($r['score'] >= 50 ? 'wn' : 'bad')); @endphp
    <li class="{{ $g }}">
        <div class="wq-medal" style="--v:{{ (int) $r['score'] }}"><b>{{ $r['score'] ?? '—' }}</b></div>
        <div class="wq-who"><a href="{{ route('m.show', ['suppliers', $r['id']]) }}">{{ $r['name'] }}</a><small>{{ FieldMask::text('suppliers', 'cat', $r['cat'] ?: '—') }}@if ($r['stars'])، <span aria-label="تقييمك {{ $r['stars'] }} من ٥">{{ str_repeat('★', $r['stars']) }}</span>@endif @if ($see['buys'] && ! $see['time'])، درجتُه محجوبة عن دورك@elseif ($see['buys'] && $r['score'] === null)، بلا سجل@endif</small></div>
        <div class="wq-spend">@if ($see['spend'])@if ($r['spend'] !== null)<i style="--w:{{ round($r['spend'] / $top * 100) }}%"></i>@endif<small>أنفقنا {{ $sum($r['spend'], $r['money']) }}</small>@elseif ($see['buys'])<small>الإنفاق {{ $mask }}</small>@endif</div>
        <dl>@if ($see['orders'])<div><dt>أوامر</dt><dd><a href="{{ route('m.index', ['purchases', 'f' => ['supplierId' => $r['id']]]) }}">{{ $r['orders'] }}</a></dd></div>@endif
            @if ($see['state'])<div><dt>مستلمة</dt><dd>{{ $r['received'] }}</dd></div>@endif
            @if ($see['time'])<div><dt>في موعدها</dt><dd>@if ($r['onTimeRate'] === null)لا مواعيد@else{{ $r['onTimeRate'] }}٪ <small>من {{ $r['onTimeBase'] }}</small>@endif</dd></div>@endif
            @if ($see['state'])<div class="{{ $r['returned'] ? 'late' : '' }}"><dt>مرتجعات</dt><dd>{{ $r['returned'] ?: '—' }}</dd></div>
            <div><dt>مفتوحة</dt><dd>{{ $r['open'] ?: '—' }}</dd></div>@endif
            @if ($see['unpaid'])<div class="{{ $r['unpaid'] ? 'soon' : '' }}"><dt>غير مسدَّد</dt><dd>{{ $r['unpaid'] ?: '—' }}</dd></div>@endif</dl>
    </li>
@empty<li class="z">لا موردين مسجَّلين</li>@endforelse
</ol>
@if ($odoo)@include('_vendor_orders')@endif
<details class="wq-panel"><summary>كيف تُحسب الدرجة؟</summary><div class="wq-pb"><p class="wq-nil">الدرجة من ١٠٠ = الالتزام بالموعد ×٦٠٪ + (١ − نسبة المرتجعات) ×٤٠٪. نسبة المرتجعات من الأوامر المسلَّمة فعلاً، ولا درجة لمن لم يُسلَّم منه شيء بعد. الإلغاء لا يُحتسب ضد المورد.<br>
    الالتزام بالموعد يقارن تاريخَ الاستلام المسجَّل بموعد التسليم. والأمرُ الذي استُلم بلا تاريخٍ مسجَّل يُقدَّر بآخر تحديثٍ له.<br>
    لا تُجمَع عملتان إلا بسعر صرفٍ مسجَّل، وإلا فكلُّ عملةٍ وحدَها.<br>
    النجوم من حقل «التقييم» في ملف المورد: رأيك أنت، مستقلٌّ عن الأرقام.</p></div></details>
@endsection
