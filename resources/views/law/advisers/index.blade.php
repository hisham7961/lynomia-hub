@extends('layouts.app')
@section('title', 'مستشارون من الخارج')
@section('content')
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏛️</span><div><h2>مستشارون من الخارج</h2><p>من سُلِّمت إليه أوراقٌ من خارج المنشأة، وعن أيِّ شيء، وإلى متى.</p></div></div>
@foreach (['waiting' => 'ينتظر الاعتماد', 'open' => 'قائم', 'over' => 'انتهى'] as $k => $head)@if ($$k)
<section class="sl-src"><h3>{{ $head }}</h3><ul class="lw-l">@foreach ($$k as $x)<li class="lw-f"><div><a href="{{ route('law.advisers.show', $x['id']) }}"><bdi>{{ $x['name'] }}</bdi></a><small>{{ $x['discipline'] }}، {{ $x['company'] }}</small></div>
    <small>{{ $x['kind'] }}: {{ $x['title'] }}<span class="cb-l">{{ $x['state'] }}، من <bdi>{{ $x['from'] }}</bdi> إلى <bdi>{{ $x['until'] }}</bdi></span></small></li>@endforeach</ul></section>@endif @endforeach
@if (! $waiting && ! $open && ! $over)@include('partials.empty', ['art' => 'empty', 'text' => 'لم تُسلَّم أوراقٌ إلى أحد. افتح القضيةَ أو العقدَ أو الكيان، ثم «سلّم أوراقاً لمستشار».'])@endif
@endsection
