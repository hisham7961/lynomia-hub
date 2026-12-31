@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'كتالوج العهد')
@section('content')
@php
    $noHeld = FieldMask::hidden('assets', 'holderId');
    $noType = ! \App\Support\Assets\Custody::byType();
    $tot = collect($cats);
    $val = $tot->pluck('value')->filter(fn ($v) => $v !== null)->sum();
    $worth = $tot->contains(fn ($c) => $c['value'] !== null);
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('assets')['color'] }}">
    <span class="lx-ico">🏷️</span><div><h2>كتالوج العهد</h2><p>@if ($noType)الأصناف {{ FieldMask::TEXT }}، والعهدُ في الجدول الكامل@elseif ($noHeld)<b>{{ number_format($tot->sum('n')) }}</b> عهدة في <b>{{ number_format($tot->count()) }}</b> صنفاً، ومن يحملها محجوب عن دورك@else<b>{{ number_format($tot->sum('n')) }}</b> عهدة في <b>{{ number_format($tot->count()) }}</b> صنفاً، <b>{{ number_format($tot->sum('held')) }}</b> بيد موظفين و<b>{{ number_format($tot->sum('free')) }}</b> متاحة@endif{{ $worth ? '، بقيمة ' : '' }}@if ($worth)<b>{{ number_format($val, 0) }}</b> {{ $cur }}@endif</p></div>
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
        @if ($c['held'] !== null)<span class="wq-split" aria-hidden="true"><i style="flex-grow:{{ (int) $c['held'] }}"></i><i class="fr" style="flex-grow:{{ (int) $c['free'] }}"></i></span>@endif
        <small>{{ $c['held'] === null ? 'الحائزون محجوبون عن دورك' : number_format($c['held']) . ' بيد موظف، ' . number_format($c['free']) . ' متاحة' }}@if ($c['value'] !== null && $c['value'] > 0)، {{ number_format($c['value'], 0) }} {{ $cur }}@endif</small>
    </a></li>
    @if ($loop->last)</ul>@endif
@empty
    @includeWhen(! $noType, 'partials.empty', [
        'icon' => '🏷️',
        'text' => 'لا عهدة مسجَّلة بعد — أضف أولى العهد ويولّد النظام كودها وملصقها تلقائياً.',
        'cta' => hub_can(auth()->user(), 'assets', 'a') ? route('m.create', 'assets') : null,
        'ctaLabel' => '＋ عهدة جديدة',
    ])
@endforelse
@endsection
