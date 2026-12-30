@extends('layouts.app')
@section('title', 'لوحاتي')
@section('content')
<div class="hero"><div><h2>🧩 لوحاتي</h2>
    <div class="sub">ابنِ لوحةً من الودجات المتاحة لك — واجعل إحداها افتراضية تُفتح معك.</div></div></div>

<div class="pe-boards">
        @forelse ($boards as $b)
            <article><a class="mini-b" href="{{ route('dashboard', ['d' => $b->id]) }}" aria-label="افتح {{ $b->name }}">@for ($i = 0; $i < min(9, (int) $b->widgets_count); $i++)<i></i>@endfor</a>
                <div><a href="{{ route('dashboard', ['d' => $b->id]) }}"><b>{{ $b->name }}</b></a>
                    <small>{{ $b->widgets_count }} ودجة@if ($b->role_id)، لوحة دور@endif</small></div>
                <footer>@if ($b->is_default)<span class="bdg ok">افتراضية</span>@endif
                    @if ($b->shared)<span class="bdg g">منشورة</span>@endif
                    @if ($b->editableBy(auth()->user()))
                        <a class="btn ghost xs" href="{{ route('boards.edit', $b->id) }}">تعديل</a>
                    @endif</footer></article>
        @empty
            <p class="pe-none">لا لوحات بعد — أنشئ أولاها</p>
        @endforelse
    <div class="new"><h3>لوحة جديدة</h3>
    <form method="POST" action="{{ route('boards.store') }}" class="row">
        @csrf
        <div class="fld fw"><label>اسم اللوحة <b class="req">*</b></label>
            <input class="inp" name="name" required maxlength="80" placeholder="مثال: متابعة التشغيل اليومية"></div>
        <button class="btn">إنشاء</button>
    </form>
    </div>
</div>
@endsection
