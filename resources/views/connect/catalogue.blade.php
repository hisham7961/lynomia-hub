@extends('layouts.app')
@section('title', 'دليل المزودين · الموصلات')
@section('content')
@php $line = static fn (array $p): string => $p['state'] === 'live_verified' ? 'w3' : ($p['can_be_connected'] ? 'w2' : 'w1'); @endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🧭</span><div><h2>دليل المزودين</h2><p>من يمكن أن يُقرأ منه، وإلى أين ثبت موصله. الدرجة محسوبة من قراءة وقعت، ولا يكتبها أحد</p></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('connect.index') }}">ما هو مربوط</a>
</div>
<ul class="tc-roads" aria-label="معنى الخطوط">
    <li><i class="w3" aria-hidden="true"></i><b>قرأ حساباً حقيقياً</b> وأكد شخص ما قُرئ</li>
    <li><i class="w2" aria-hidden="true"></i><b>مبني</b> وينتظر حساباً حقيقياً يثبته</li>
    <li><i class="w1" aria-hidden="true"></i><b>لا يُربط من هنا</b> ومكتوب لماذا</li>
</ul>
@unless ($mayConnect)<p class="tc-none">ربط الحسابات لمن يدير الموصلات في شركة مفعّلة.</p>@endunless
<div class="tc-cat">
@foreach ($areas as $area => $those)
    <section><h4>{{ $those[0]['area_said'] }}</h4>
        <ul>@foreach ($those as $p)
            <li class="{{ $line($p) }}"><b><a href="{{ route('connect.provider', $p['key']) }}">{{ $p['name'] }}</a></b><em>{{ $p['said'] }}</em>
                <span>@if ($p['datasets']){{ implode('، ', array_column($p['datasets'], 'name')) }}@elseif ($p['why']){{ $p['why'] }}@endif</span></li>
        @endforeach</ul></section>
@endforeach
</div>
@endsection
