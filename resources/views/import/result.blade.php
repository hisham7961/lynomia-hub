@extends('layouts.app')
@section('title', 'نتيجة الاستيراد — ' . $def['label'])
@section('content')
@include('partials.pagehead', ['icon' => $ok ? '✅' : '⚠️', 'title' => 'اكتمل الاستيراد إلى ' . $def['label'],
    'crumb' => $def['label'], 'crumbUrl' => route('m.index', $module),
    'back' => route('m.index', $module), 'backLabel' => $def['label']])
<ol class="rz-way" aria-label="خطوات الاستيراد"><li class="done"><i aria-hidden="true"></i>الملف</li><li class="done"><i aria-hidden="true"></i>المطابقة</li><li class="now" aria-current="step"><i aria-hidden="true"></i>النتيجة</li></ol>
@php $rzAll = max(1, $ok + count($skipped)); @endphp
<section class="rz-out">
    <div class="rz-sum"><div class="ok" style="flex:{{ max(.35, $ok / $rzAll) }}"><b>{{ number_format($ok) }}</b><span>سجل مستورد</span></div>
        <div class="{{ count($skipped) ? 'bad' : 'nil' }}" style="flex:{{ max(.25, count($skipped) / $rzAll) }}"><b>{{ count($skipped) }}</b><span>صف متخطى</span></div></div>
    @if (count($skipped))
        <h3>أسباب التخطي @if (count($skipped) > 15)<small>أول ١٥</small>@endif</h3>
        <ol>@foreach (array_slice($skipped, 0, 15) as $s)<li>{{ $s }}</li>@endforeach</ol>
    @endif
    <div class="rz-do">
        <a class="btn p" href="{{ route('m.index', $module) }}">فتح {{ $def['label'] }}</a>
        <a class="btn ghost" href="{{ route('m.import', $module) }}">استيراد ملف آخر</a>
    </div>
</section>
@endsection
