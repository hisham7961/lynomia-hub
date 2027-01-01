@extends('layouts.portal')
@section('title', 'أعمالي')
@section('content')
@php use App\Models\AdviserEngagement; @endphp
<section class="sl-src"><h3>ما سُلِّم إليك</h3>
    @if ($open)<ul class="lw-l">@foreach ($open as $e)<li class="lw-f"><div><a href="{{ route('adviser.show', $e->id) }}">{{ $e->title }}</a><small>{{ $e->company?->name_ar }}</small></div><small>إلى <bdi>{{ $e->ends_on->toDateString() }}</bdi></small></li>@endforeach</ul>
    @else<p class="wq-nil">لا شيءَ مفتوحٌ لك اليوم.</p>@endif</section>
@if ($over)<section class="sl-src"><h3>انتهى</h3><ul class="lw-l">@foreach ($over as $e)<li class="lw-f"><div><b>{{ $e->title }}</b></div><small>انتهى <bdi>{{ ($e->ended_at ?? $e->ends_on)->toDateString() }}</bdi></small></li>@endforeach</ul></section>@endif
@endsection
