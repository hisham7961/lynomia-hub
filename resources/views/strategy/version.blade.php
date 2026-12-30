@extends('layouts.app')
@section('title', 'النسخة ' . $v->version)
@section('content')
@php use App\Support\Insights\Strategy\PlanPage; @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🧭</span><div><h2>النسخة {{ $v->version }}، {{ PlanPage::VERSION[$v->state] }}</h2><p><a href="{{ route('strategy.show', $p->id) }}">{{ $p->name }}</a>، من <bdi>{{ $v->starts_on->toDateString() }}</bdi> إلى <bdi>{{ $v->ends_on->toDateString() }}</bdi>{{ $v->owner ? '. صاحبها ' . $v->owner->name : '' }}</p></div></div>
@if ($mayDecide)<div class="wq-next"><p>اقرأها ثم اعتمدها. @if ($v->base_version)<a href="{{ route('strategy.difference', [$p->id, 'to' => $v->version]) }}">ما الذي تغيّر فيها؟</a>@endif</p><div>@include('strategy._approve')</div></div>@endif
<section class="wq-box">
@if (filled($v->aim))<p class="wq-say"><b>إلى أين:</b> {{ $v->aim }}</p>@endif
@if (filled($v->because))<p class="wq-say"><b>لماذا تغيّرت:</b> {{ $v->because }}</p>@endif
@if (filled($v->trade_off))<p class="wq-say"><b>ما نتركه لأجلها:</b> {{ $v->trade_off }}</p>@endif
@if ($v->state === 'cancelled')<p class="wq-say wn"><b>أُلغيت:</b> {{ $v->decided_note }}</p>@endif
@include('strategy._whole')</section>
<section class="sl-src"><h3>على ماذا بُنيت</h3>@if ($analysis['all'])@include('strategy._analysis', ['tools' => null])@else<p class="wq-nil">لم يُكتب تحليل.</p>@endif</section>
@includeWhen($mayDecide, 'strategy._return')
@endsection
