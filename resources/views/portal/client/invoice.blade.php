@extends('layouts.portal')
@section('title', 'فاتورة')
@section('content')
@php $none = \App\Support\Collaboration\ClientPortalData::none(...); @endphp

<a class="po-back" href="{{ route('portal.invoices') }}">→ كل الفواتير</a>
@php $total = (float) $inv->total; $w = $total > 0 ? max(0, min(100, (float) $inv->paid * 100 / $total)) : 0; @endphp
<article class="po-sheet bill h-teal">
    <header><small>{{ $inv->kind ?: 'فاتورة' }}</small><h2>{{ $inv->doc_no }}</h2><span class="bdg">{{ $inv->state ?: $none('fin', 'state') }}</span></header>
    <p class="sum">{{ $inv->total === null ? $none('fin', 'total', '0.000') : number_format($total, 3) }} <small>{{ $inv->currency ?: '' }}</small></p>
    <div class="po-bar {{ $inv->total === null || $inv->paid === null ? 'none' : '' }}" aria-hidden="true"><i style="--w:{{ $w }}%"></i></div>
    <dl class="po-facts">
        <div><dt>الإجمالي</dt><dd>{{ $inv->total === null ? $none('fin', 'total', '0.000') : number_format($total, 3) }} {{ $inv->currency ?: '' }}</dd></div>
        <div><dt>المدفوع</dt><dd>{{ $inv->paid === null ? $none('fin', 'paid', '0.000') : number_format((float) $inv->paid, 3) }} {{ $inv->currency ?: '' }}</dd></div>
        <div><dt>التاريخ</dt><dd>{{ $inv->date ? \Illuminate\Support\Str::of((string) $inv->date)->substr(0, 10) : $none('fin', 'date') }}</dd></div>
        <div><dt>الاستحقاق</dt><dd>{{ $inv->due ? \Illuminate\Support\Str::of((string) $inv->due)->substr(0, 10) : $none('fin', 'due') }}</dd></div>
    </dl>
</article>

@endsection
