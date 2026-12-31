@extends('layouts.portal')
@section('title', 'الفواتير')
@section('content')
@php $none = \App\Support\Collaboration\ClientPortalData::none(...); @endphp

<div class="po-hi"><div><h2>فواتيرُك</h2><p>فواتيرُ المبيعات والمقبوضاتُ الخاصّة بك</p></div></div>

@if ($invoices->isEmpty())
    <div class="cportal-empty"><h3>لا بيانات بعد</h3><p>لا فواتيرَ لك حتى الآن.</p></div>
@else
    <div class="po-bills">
    @foreach ($invoices as $inv)
        <a href="{{ route('portal.invoice', $inv->id) }}"><span><b>{{ $inv->doc_no }}</b><small>{{ $inv->kind ?: $none('fin', 'kind') }}</small></span>
            <span><small>صدرت</small>{{ $inv->date ? \Illuminate\Support\Str::of((string) $inv->date)->substr(0, 10) : $none('fin', 'date') }}</span><span><small>تستحقّ</small>{{ $inv->due ? \Illuminate\Support\Str::of((string) $inv->due)->substr(0, 10) : $none('fin', 'due') }}</span>
            <span class="bdg">{{ $inv->state ?: $none('fin', 'state') }}</span>
            <strong>{{ $inv->total === null ? $none('fin', 'total', '0.000') : number_format((float) $inv->total, 3) }} <small>{{ $inv->currency ?: '' }}</small></strong></a>
    @endforeach
    </div>
@endif

@endsection
