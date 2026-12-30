@extends('layouts.portal')
@section('title', 'المحادثات')
@section('content')

<div class="po-hi"><div><h2>محادثاتك</h2><p>القنواتُ والرسائلُ المشترَكة معك</p></div></div>

@if ($conversations->isEmpty())
    <div class="cportal-empty"><h3>لا بيانات بعد</h3><p>لا محادثاتٍ مُشارَكةً معك حتى الآن.</p></div>
@else
    <div class="po-stubs">
        @foreach ($conversations as $c)
            <a href="{{ route('portal.conversation', $c->id) }}"><span class="stub" aria-hidden="true">{{ $c->kind === 'dm' ? '✉️' : '💬' }}</span>
                <span class="tx"><b>{{ $c->title ?: 'محادثة' }}</b><small>{{ $c->kind === 'dm' ? 'رسالة مباشرة' : 'قناة' }}</small></span>
                <span class="dt"><small>{{ $c->updated_at ? \Illuminate\Support\Str::of((string) $c->updated_at)->substr(0, 16) : '' }}</small></span></a>
        @endforeach
    </div>
@endif

@endsection
