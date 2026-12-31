@extends('layouts.app')
@section('title', 'مراجعة ' . $r->on_day->toDateString())
@section('content')
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🧭</span><div><h2>مراجعة {{ $r->on_day->translatedFormat('j F Y') }}</h2><p><a href="{{ route('strategy.show', $p->id) }}">{{ $p->name }}</a>، بأرقام ذلك اليوم. لا تُعدَّل</p></div></div>
<section class="sl-change"><p class="sl-fig">{{ $sentence }}</p>@if (filled($r->note))<p class="sl-note">{{ $r->note }}</p>@endif
    @if ($r->next_on)<p class="wq-nil">المراجعةُ التالية <bdi>{{ $r->next_on->toDateString() }}</bdi>.</p>@endif</section>
<section class="sl-why"><h3>كما كانت</h3>@if ($moved)<p class="sub">«كان» يعني في المراجعة التي قبلها.</p>@endif @include('strategy._lines', ['lines' => $lines])</section>
<section class="sl-next"><h3>القرار</h3>
@if ($decision)<p><a href="{{ $decision['url'] }}">{{ $decision['title'] }}</a>{{ $decision['status'] ? '، ' . $decision['status'] : '' }}</p>
@elseif ($r->decision_id)<p>{{ $decisionGone ? 'حُذف القرارُ الذي سُجّل لهذه المراجعة.' : 'لهذه المراجعة قرارٌ لا يظهر لحسابك.' }}</p>
@elseif ($mayDecide)<p>إن خرجتم بقرار فسجّلوه هنا. يذهب إلى سجل القرارات، واحداً لكلِّ مراجعة.</p>
    <form method="POST" action="{{ route('strategy.act', $p->id) }}" class="sl-task">@csrf<input type="hidden" name="do" value="decision"><input type="hidden" name="review" value="{{ $r->id }}">
        <label class="wide">القرار<input class="inp" name="title" maxlength="300" value="{{ old('title') }}" required></label><label class="wide">لماذا؟<textarea class="inp" name="reason" rows="2" maxlength="3000">{{ old('reason') }}</textarea></label>
        <label>المسؤول<select class="inp" name="exec_id"><option value="">غير محدد</option>@foreach ($people as $id => $n)<option value="{{ $id }}" @selected(old('exec_id') === $id)>{{ $n }}</option>@endforeach</select></label>
        <label>الموعد<input class="inp mono" type="date" name="due" value="{{ old('due') }}"></label><button class="btn p">سجّل القرار</button></form>
@else<p>لم يُسجَّل لها قرار.</p>@endif</section>
@endsection
