@extends('layouts.app')
@section('title', 'مركز الأمان')
@section('content')
@include('security.parts.header')

{{-- وضعيةٌ بعلاجها، ثم المكابح، ثم أبوابُ المراكز --}}
@include('security.parts.posture')
@include('security.parts.freeze')
@include('security.parts.kpis')

{{-- من داخلٌ الآن، ومن يطاله الاختراق، ومن يطرق، وما وقع --}}
@include('security.parts.sessions')
@include('security.parts.exposure')
@include('security.parts.radar')
@include('security.parts.events')

<div class="se-duo">
    @include('security.parts.failed')
    @include('security.parts.idle')
    @include('security.parts.secrets')
    @include('security.parts.roles')
    @include('security.parts.exports')
</div>
@endsection
