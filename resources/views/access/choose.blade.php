@extends('layouts.app')
@section('title', 'اختر الشركة')
@section('content')
@component('partials.pagehead', ['icon' => '🏢', 'title' => 'اختر الشركة', 'crumb' => 'الشركات', 'sub' => $why])@endcomponent
<form method="POST" action="{{ route('company.switch') }}" class="card wq-invite">
    @csrf
    @foreach ($companies as $id => $name)
        <button class="btn ghost" name="company" value="{{ $id }}">{{ $name }}</button>
    @endforeach
    <p class="wide">تبدّلها متى شئت من أعلى الصفحة. وللجمع بين الشركات اطلبه من مالك النظام.</p>
</form>
@endsection
