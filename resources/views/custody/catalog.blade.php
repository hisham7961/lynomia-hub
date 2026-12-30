@extends('layouts.app')
@section('title', 'كتالوج العهد')
@section('content')
@php
    $tot = collect($cats);
    $val = $tot->pluck('value')->filter(fn ($v) => $v !== null)->sum();
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('assets')['color'] }}">
    <span class="lx-ico">🏷️</span><div><h2>كتالوج العهد</h2><p><b>{{ number_format($tot->sum('n')) }}</b> عهدة في <b>{{ number_format($tot->count()) }}</b> صنفاً، <b>{{ number_format($tot->sum('held')) }}</b> بيد موظفين و<b>{{ number_format($tot->sum('free')) }}</b> متاحة@if ($tot->contains(fn ($c) => $c['value'] !== null))، بقيمة <b>{{ number_format($val, 0) }}</b> {{ $cur }}@endif</p></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('assets.life') }}">دورة الحياة</a>
    <a class="btn ghost sm" href="{{ route('m.index', 'assets') }}">الجدول الكامل</a>
    @if (hub_can(auth()->user(), 'assets', 'a'))<a class="btn p sm" href="{{ route('m.create', 'assets') }}">＋ عهدة جديدة</a>@endif
</div>

{{-- المسحُ من قلب العهدة: أصلٌ قائم يُفتح، ومنتجٌ معروف يسجَّل قطعةً، ومجهولٌ يُستكشف --}}
@include('identity._scan')

{{-- ما خرج بتصريحٍ ولم يعد: التصريحُ بلا متابعةٍ ورقةٌ لا حارس --}}
@if (count($overdue))
<section class="wq-gate"><h3>خرجت بتصريحٍ ولم تعد <small>{{ count($overdue) }}</small></h3>
    <ul class="wq-tags">@foreach ($overdue as $o)<li class="late"><b>متأخرة {{ $o['late'] }} يوماً</b><a href="{{ route('m.show', ['assets', $o['assetId']]) }}">{{ $o['asset'] }}</a><small>{{ $o['action'] }} إلى {{ $o['to'] }}، كان موعدها <bdi class="mono">{{ $o['due'] }}</bdi></small><bdi class="mono">{{ $o['permit'] }}</bdi></li>@endforeach</ul></section>
@endif

@forelse ($cats as $c)
    @if ($loop->first)<ul class="wq-cab">@endif
    <li><a href="{{ route('custody.category', $c['code']) }}">
        <span class="wq-knob" aria-hidden="true">{{ $c['icon'] }}</span>
        <b>{{ $c['name'] }}</b><bdi class="mono">{{ $c['code'] }}</bdi>
        <strong>{{ number_format($c['n']) }}</strong>
        <span class="wq-split" aria-hidden="true"><i style="flex-grow:{{ (int) $c['held'] }}"></i><i class="fr" style="flex-grow:{{ (int) $c['free'] }}"></i></span>
        <small>{{ number_format($c['held']) }} بيد موظف، {{ number_format($c['free']) }} متاحة@if ($c['value'] !== null && $c['value'] > 0)، {{ number_format($c['value'], 0) }} {{ $cur }}@endif</small>
    </a></li>
    @if ($loop->last)</ul>@endif
@empty
    @include('partials.empty', [
        'icon' => '🏷️',
        'text' => 'لا عهدة مسجَّلة بعد — أضف أولى العهد ويولّد النظام كودها وملصقها تلقائياً.',
        'cta' => hub_can(auth()->user(), 'assets', 'a') ? route('m.create', 'assets') : null,
        'ctaLabel' => '＋ عهدة جديدة',
    ])
@endforelse
@endsection
