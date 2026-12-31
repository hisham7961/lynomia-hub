@extends('layouts.portal')
@section('title', 'مشروع')
@section('content')
@php $none = \App\Support\Collaboration\ClientPortalData::none(...); @endphp

<a class="po-back" href="{{ route('portal.projects') }}">→ كل المشاريع</a>
@php $done = max(0, min(100, (float) $project->progress)); @endphp
<div class="po-hero h-aqua">
    <div><h2>{{ $project->name }}</h2>
        <p>@if ($clientName){{ $clientName }}@endif @if ($engagementName)، {{ $engagementName }}@endif</p></div>
    <b class="n">{{ $project->progress !== null ? (int) round((float) $project->progress) . '٪' : $none('projects', 'progress') }}</b>
    <div class="po-bar {{ $project->progress === null ? 'none' : '' }}" role="img" aria-label="التقدّم"><i style="--w:{{ $done }}%"></i></div>
    <ol>
        <li><small>البداية</small><b>{{ $project->start_date ? \Illuminate\Support\Str::of((string) $project->start_date)->substr(0, 10) : $none('projects', 'start_date') }}</b></li>
        <li><small>الإطلاق المتوقّع</small><b>{{ $project->launch_exp ? \Illuminate\Support\Str::of((string) $project->launch_exp)->substr(0, 10) : $none('projects', 'launch_exp') }}</b></li>
        <li><small>الإطلاق الفعليّ</small><b>{{ $project->launch_act ? \Illuminate\Support\Str::of((string) $project->launch_act)->substr(0, 10) : $none('projects', 'launch_act') }}</b></li>
    </ol>
</div>
<div class="po-room">
    <div>@if ($project->description)<h3>عن المشروع</h3><p class="txt">{{ $project->description }}</p>@else<p class="tk-hint">{{ $none('projects', 'description', 'لا وصفَ مكتوبٌ لهذا المشروع.') }}</p>@endif</div>
    <dl class="po-facts"><div><dt>الحالة</dt><dd>{{ $project->status ?: $none('projects', 'status') }}</dd></div><div><dt>الأولوية</dt><dd>{{ $project->priority ?: $none('projects', 'priority') }}</dd></div></dl>
</div>

@endsection
