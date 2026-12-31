@extends('layouts.app')
@section('title', 'المؤهَّلون لمراجعة القواعد')
@section('content')
@php $post = route('law.rules.act'); $may = \App\Support\Law\Rules\RuleScope::approves(auth()->user()); $today = today()->toDateString(); @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">⚖️</span><div><h2>المؤهَّلون لمراجعة القواعد</h2><p>لا تُوقَّع قاعدةُ دولةٍ إلا بيد شخصٍ سُجِّل ترخيصُه لها.</p></div><div class="spacer"></div><a class="btn ghost" href="{{ route('law.rules.packs') }}">القواعد القانونية</a></div>
<section class="sl-src lw-c"><h3>المسجَّلون</h3>
    @if ($rows->isEmpty())<p class="wq-nil">لم يُسجَّل أحدٌ بعد، فلا تُوقَّع قاعدة.</p>
    @else<ul class="lw-l">@foreach ($rows as $q)@php $isOver = $q->ends_on?->toDateString() < $today && $q->ends_on; @endphp<li class="lw-f"><div><b><bdi>{{ $names[$q->user_id] ?? '—' }}</bdi></b><small>{{ $countries[$q->country] ?? $q->country }}، {{ $q->title }}</small><small>{{ $q->body }}، ترخيص <bdi>{{ $q->licence_no }}</bdi></small></div>
        <small>@if ($q->revoked_at)سُحب <bdi>{{ $q->revoked_at->toDateString() }}</bdi>، {{ $names[$q->revoked_by] ?? '—' }}: {{ $q->revoked_reason }}
        @else<span class="bdg {{ $isOver ? 'wn' : 'ok' }}">{{ $isOver ? 'انتهى' : 'قائم' }}</span> من <bdi>{{ $q->starts_on->toDateString() }}</bdi> {{ $q->ends_on ? 'إلى ' : '' }}<bdi>{{ $q->ends_on?->toDateString() }}</bdi>، سجّله {{ $names[$q->recorded_by] ?? '—' }}
            @if ($may)<details class="wq-more" @if (old('qualified') === $q->id) open @endif><summary>اسحبه</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="unqualify"><input type="hidden" name="qualified" value="{{ $q->id }}"><label>لماذا؟<input class="inp" name="reason" maxlength="300" value="{{ old('qualified') === $q->id ? old('reason') : '' }}" required></label><button class="btn">اسحب تأهيلَه</button></form></details>@endif @endif</small></li>@endforeach</ul>@endif
    @if ($may)<details class="wq-more" @if (old('do') === 'qualify') open @endif><summary>سجّل مؤهَّلاً</summary>
        @if ($candidates->isEmpty())<p class="wq-nil">لا حسابَ غيرَ حسابك يقرأ القواعد. أعطِ دورَه «قراءة الملف القانوني» أولاً.</p>
        @else<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="qualify">
            <label>الشخص<select class="inp" name="user" id="f-user" required><option value="">اختر</option>@foreach ($candidates as $x)<option value="{{ $x->id }}" @selected(old('user') === $x->id)>{{ $x->name }}</option>@endforeach</select></label>
            <label>الدولة<select class="inp" name="country" id="f-country" required><option value="">اختر</option>@foreach ($countries as $k => $n)<option value="{{ $k }}" @selected(old('country') === $k)>{{ $n }}</option>@endforeach</select></label>
            <label>صفتُه<input class="inp" name="title" id="f-title" maxlength="120" value="{{ old('title') }}" placeholder="محامٍ مرخَّص" required></label>
            <label>الجهةُ التي رخّصته<input class="inp" name="body" id="f-body" maxlength="200" value="{{ old('body') }}" required></label>
            <label>رقمُ الترخيص<input class="inp" name="licence_no" id="f-licence_no" maxlength="96" value="{{ old('licence_no') }}" required></label>
            <label>من<input class="inp mono" type="date" name="from" value="{{ old('from', $today) }}" required></label><label>إلى<input class="inp mono" type="date" name="until" id="f-until" value="{{ old('until') }}"></label>
            <button class="btn p">سجّله</button></form>@endif</details>@endif</section>
@endsection
