@extends('layouts.portal')
@section('title', 'الارتباطات')
@section('content')
@php $none = \App\Support\Collaboration\ClientPortalData::none(...); @endphp

<div class="po-hi"><div><h2>ارتباطاتك</h2><p>ما اتّفقنا عليه، وحالتُه، وموعدُ تجديده</p></div></div>

@if ($engagements->isEmpty())
    <div class="cportal-empty"><h3>لا بيانات بعد</h3><p>لا ارتباطاتٍ مُشارَكةً معك حتى الآن.</p></div>
@else
    <div class="po-deals">
    @foreach ($engagements as $e)
        <article><small>{{ $e->type ?: $none('engagements', 'type') }}</small><h3>{{ $e->name }}</h3>
            @if ($e->client_note)<p>{{ \Illuminate\Support\Str::limit($e->client_note, 90) }}</p>@endif
            <footer><span class="bdg">{{ $e->status ?: $none('engagements', 'status') }}</span><span><small>التجديد</small> <b>{{ $e->renewal ? \Illuminate\Support\Str::of((string) $e->renewal)->substr(0, 10) : $none('engagements', 'renewal') }}</b></span></footer></article>
    @endforeach
    </div>
@endif

@endsection
