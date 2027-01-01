@extends('layouts.app')
@section('title', 'قوائم المجموعة')
@section('content')
@php use App\Support\Group\{Runs, Statement}; $act = route('companygroups.decide', $r->id); @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏢</span><div><h2>قوائمُ {{ $g->name }}، <bdi dir="ltr">{{ Statement::said($from, $to) }}</bdi></h2></div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('companygroups.show', $g->id) }}">المجموعة</a></div>
<p class="sl-sum"><b>{{ $r->label() }}</b> <span>أعدّها {{ $by }} في <bdi dir="ltr">{{ $r->prepared_at?->format('Y-m-d H:i') }}</bdi>@if ($decider && $r->state !== 'withdrawn')، و{{ $r->state === 'refused' ? 'ردّها' : 'اعتمدها' }} {{ $decider }} في <bdi dir="ltr">{{ $r->decided_at?->format('Y-m-d H:i') }}</bdi>@endif</span></p>
@if ($r->note)<p class="sub">«{{ $r->note }}»</p>@endif
@if ($r->decision_reason)<p class="sl-note">«{{ $r->decision_reason }}»</p>@endif
@if ($changes)<p class="sl-note bad">تبدّل ما تحت هذه القوائم منذ أُعدّت: {{ implode('، ', $changes) }}. الأرقامُ أدناه كما كانت.</p>@endif
@foreach ($errors->all() as $e)<p class="sl-note bad">{{ $e }}</p>@endforeach
@if ($r->state === 'waiting')<section class="sl-next" aria-labelledby="cg-d"><h3 id="cg-d">تنتظر الاعتماد</h3>@if ($why)<p>{{ $why }}.</p>@endif
    <p>لا يعتمدها، ولا حسابٌ ثانٍ لأحدهم:</p><ul class="wq-acted">@foreach ($hands as $h)<li><span><b>{{ $h['name'] }}:</b> {{ $h['why'] }}.</span></li>@endforeach</ul>
    @if ($can['approve'] && ! $changes)@if ($owners && $c['entries'])<p>قبل أن تعتمد، اقرأ <a href="#cg-e">ما غيّره كلُّ قيدٍ في كلِّ شركة</a>.</p>@endif<form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="seen" value="{{ $r->hash }}"><button class="btn p" name="do" value="approve">اعتمدها</button></form>@endif
    @if ($can['refuse'])<details class="sl-no" @if (old('do') === 'refuse') open @endif><summary class="btn ghost">ردّها</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="seen" value="{{ $r->hash }}"><label class="wide">السبب <textarea class="inp" name="reason" rows="2" maxlength="{{ Runs::TEXT_MAX }}" required>{{ old('reason') }}</textarea></label><button class="btn" name="do" value="refuse">ردّها</button></form></details>@endif
    @if ($can['withdraw'])<form method="POST" action="{{ $act }}" class="sl-no">@csrf<input type="hidden" name="seen" value="{{ $r->hash }}"><button class="btn ghost" name="do" value="withdraw">اسحبها</button></form>@endif</section>@endif
@include('companygroups._sheet')
@include('companygroups._beneath')
@endsection
