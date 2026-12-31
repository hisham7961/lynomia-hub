@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'مركز الهوية والمسح')
@section('content')
<div class="lx-head" style="--mh:{{ hub_mod_look('products')['color'] }}">
    <span class="lx-ico">📷</span><div><h2>مركز الهوية والمسح</h2><p>@if ($nProducts !== null)<b>{{ number_format($nProducts) }}</b> طرازاً، @if ($nVerified !== null)<b>{{ number_format($nVerified) }}</b> موثّقاً، @endif @endif @if ($nAssets !== null)<b>{{ number_format($nAssets) }}</b> قطعة، @if ($nLinked !== null)<b>{{ number_format($nLinked) }}</b> مربوطة بطرازها، @endif @endif<b>{{ number_format($nIds) }}</b> معرّفاً</p></div>
    <div class="spacer"></div>
    @if (hub_can(auth()->user(), 'products', 'v'))<a class="btn ghost sm" href="{{ route('m.index', 'products') }}">سجل المنتجات</a>@endif
    <a class="btn ghost sm" href="{{ route('custody.catalog') }}">كتالوج العهد</a>
    @if (hub_can(auth()->user(), 'products', 'a'))<a class="btn p sm" href="{{ route('m.create', 'products') }}">＋ منتج يدوياً</a>@endif
</div>
@include('identity._scan')
@if ($recent->isNotEmpty())
<header class="wq-h"><h3>أحدث المنتجات</h3></header>
<ul class="wq-codes">@foreach ($recent as $p)<li><a href="{{ route('m.show', ['products', $p->id]) }}"><span class="wq-bc" aria-hidden="true"></span><bdi class="mono">{{ $p->code }}</bdi><b>{{ \Illuminate\Support\Str::limit(FieldMask::title('products', $p), 50) }}</b><small>{{ implode('، ', array_filter([$p->brand, $p->type])) ?: (FieldMask::hidden('products', ['brand', 'type']) ? 'النوع محجوب' : '—') }}</small>@unless (FieldMask::hidden('products', 'status'))<span class="bdg {{ hub_tone($p->status) }}">{{ $p->status ?: '—' }}</span>@endunless</a></li>@endforeach</ul>
@endif
@if ($lookups->isNotEmpty())
<header class="wq-h"><h3>آخر الاستكشافات الخارجية</h3><small>الجواب محفوظ {{ (int) setting('identity.cache_days', 30) }} يوماً</small></header>
<ol class="wq-tape wide">@foreach ($lookups as $l)<li class="{{ $l->status === 'found' ? 'ok' : 'soon' }}"><b>{{ $l->status === 'found' ? 'عُرف' : 'لم يُعرف' }}</b><bdi class="mono">{{ $l->norm }}</bdi><small>@if ($l->status === 'found' && ($l->result['name'] ?? '')){{ \Illuminate\Support\Str::limit($l->result['name'], 40) }}، @endif وُفّر {{ number_format($l->hits) }} نداءً، {{ optional($l->checked_at)->format('Y-m-d H:i') }}</small></li>@endforeach</ol>
@endif
@endsection
