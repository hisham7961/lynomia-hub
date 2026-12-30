@extends('layouts.app')
@section('title', 'مركز العهدة المالية')
@section('content')
@php
    // المبلغُ يحترم حجبَ الدور (custody.amount) — لا كشفَ رقمٍ خارج field-mode
    $amtMode = hub_field_mode(auth()->user(), 'custody', 'amount');
    $money = fn ($v) => $amtMode === 'hide' ? '••• محجوب' : number_format((float) $v, 3, '.', '');
    $kinds = [
        'advance' => 'سلفة', 'charge' => 'شحن', 'expense' => 'مصروف', 'repayment' => 'سداد',
        'transfer_in' => 'تحويل وارد', 'transfer_out' => 'تحويل صادر', 'deduction' => 'خصم راتب',
        'settlement' => 'تسوية', 'correction' => 'تصحيح', 'reversal' => 'عكس',
    ];
@endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico">💰</span><div><h2>مركز العهدة المالية</h2><p>الرصيدُ من الحركات، والخطأُ يُصحَّح بعكسٍ لا بمحو</p></div>
    <div class="spacer"></div>
</div>
@if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if (session('err'))<div class="flash bad">{{ session('err') }}</div>@endif
<div class="wq-bank">
<section><h3>أرصدةُ المحافظ</h3>
    <ul class="wq-wals">@forelse ($sums as $s)
        @php $emp = $emps->get($s->employee_id); @endphp
        <li class="{{ $amtMode !== 'hide' && (float) $s->bal < 0 ? 'late' : '' }}"><a href="{{ route('custody.wallet.employee', $s->employee_id) }}"><b>{{ $emp?->name ?? '—' }}</b><strong class="mono">{{ $money($s->bal) }}</strong><small>{{ $cur }}</small></a></li>
    @empty<li class="z">لا حركاتِ عهدةٍ بعد.</li>@endforelse</ul></section>
<aside><h3>أحدثُ الحركات</h3>
    <ol class="wq-tape">@forelse ($recent as $m)<li><b>{{ $kinds[$m->kind] ?? $m->kind }}</b><bdi class="mono">{{ (int) $m->sign > 0 ? '+' : '−' }} {{ $money($m->amount) }}</bdi><small>{{ (int) $m->sign > 0 ? 'زيادة' : 'نقص' }}، {{ optional($m->at)->format('Y-m-d') }}</small></li>@empty<li class="z">لا حركاتٍ.</li>@endforelse</ol></aside>
</div>
@endsection
