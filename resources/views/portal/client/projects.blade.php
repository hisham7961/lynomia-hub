@extends('layouts.portal')
@section('title', 'المشاريع')
@section('content')

<div class="po-hi"><div><h2>مشاريعك</h2><p>أين وصل كلُّ مشروع، للاطّلاع</p></div></div>

@if ($projects->isEmpty())
    <div class="cportal-empty"><h3>لا بيانات بعد</h3><p>لا مشاريعَ مُشارَكةً معك حتى الآن.</p></div>
@else
    <div class="po-jobs h-aqua">
    @foreach ($projects as $p)
        <a class="po-job" href="{{ route('portal.project', $p->id) }}"><b>{{ $p->name }}</b><em>{{ $p->progress !== null ? (int) round((float) $p->progress) . '٪' : '—' }}</em>
            <span class="po-bar {{ $p->progress === null ? 'none' : '' }}" aria-hidden="true"><i style="--w:{{ max(0, min(100, (float) $p->progress)) }}%"></i></span>
            <small>{{ $p->status ?: '—' }}</small><small>الإطلاق المتوقّع {{ $p->launch_exp ? \Illuminate\Support\Str::of((string) $p->launch_exp)->substr(0, 10) : '—' }}</small></a>
    @endforeach
    </div>
@endif

@endsection
