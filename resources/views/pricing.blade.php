@extends('layouts.app')
@section('title', 'الباقات والتسعير')
@section('content')
<div class="lx-head" style="--mh:{{ hub_mod_look('plans')['color'] }}">
    <span class="lx-ico">💳</span><div><h2>الباقات والتسعير</h2></div><div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('m.index', 'plans') }}">جدول الباقات</a>
</div>
@include('pricing_body')
@endsection
