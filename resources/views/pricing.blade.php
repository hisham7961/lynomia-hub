@extends('layouts.app')
@section('title', 'الباقات والتسعير')
@section('content')
<div class="lx-head" style="--mh:{{ hub_mod_look('plans')['color'] }}">
    <span class="lx-ico">💳</span><div><h2>الباقات والتسعير</h2></div><div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('m.index', 'plans') }}">جدول الباقات</a>
</div>
@if ($sold)<nav class="tabs" aria-label="الباقات والتسعير"><a class="tab {{ $view === 'plans' ? 'on' : '' }}" @if ($view === 'plans') aria-current="page" @endif href="{{ route('pricing') }}">الباقات</a><a class="tab {{ $view === 'orders' ? 'on' : '' }}" @if ($view === 'orders') aria-current="page" @endif href="{{ route('pricing', ['view' => 'orders']) }}">هامش أوامر البيع</a></nav>@endif
@include($view === 'orders' ? 'pricing_orders' : 'pricing_body')
@endsection
