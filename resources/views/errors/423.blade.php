@extends('errors.layout')
@php $broken = $exception?->getPrevious() instanceof \App\Support\Documents\Sealing\SealBroken; @endphp
@section('code', '423')
@section('icon', $broken ? '🔐' : '🧫')
@section('title', $broken ? 'الملف لا يُفتح' : 'محجوز مؤقتاً')
