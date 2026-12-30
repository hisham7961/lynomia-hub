@extends('layouts.app')
@section('title', 'تعديل مسار — ' . $flow->name)
@section('content')
<div class="hero">
    <div>
        <h2>✏️ تعديل المسار</h2>
        <div class="sub">
            {{ $def['label'] }} · شُغّل <b>{{ $flow->runs }}</b> مرة
            @if ($flow->last_run_at)· آخر تشغيل {{ $flow->last_run_at->diffForHumans() }}@endif
           ، والتعديل يحفظ العدّاد والتاريخ.
        </div>
    </div>
    <a class="btn ghost sm" href="{{ route('flows.index', ['m' => $module]) }}">← كل المسارات</a>
</div>

<div class="tc-bench">
    <div class="tc-build">@include('flows._form')</div>
    <aside>
        <h3>المسار كما هو محفوظ الآن</h3>
        @include('flows._track', ['flow' => $flow, 'mark' => []])
        <p>جرّبه على سجل حقيقي قبل أن تعتمد التعديل: لا إشعار يُرسل ولا مهمة تُنشأ.</p>
        <a class="btn" href="{{ route('flows.sandbox', $flow->id) }}">🧪 افتح التجربة الجافة</a>
    </aside>
</div>
<script src="{{ asset('js/pages-tech.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
