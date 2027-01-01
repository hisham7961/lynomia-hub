@extends('layouts.app')
@section('title', 'أوراقٌ لمستشار')
@section('content')
@php use App\Models\AdviserEngagement; $today = today(); @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏛️</span><div><h2>أوراقٌ لمستشار</h2><p>{{ $kind }}: {{ $of['name'] }}</p></div><div class="spacer"></div><a class="btn ghost" href="{{ $of['url'] }}">رجوع</a></div>
@if ($errors->any())<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
<form method="POST" action="{{ route('law.advisers.store') }}" class="sl-src">@csrf<input type="hidden" name="of" value="{{ $of['type'] }}"><input type="hidden" name="id" value="{{ $of['id'] }}">
    <h3>من هو</h3>
    <div class="wq-invite">
        <label>اسمُه<input class="inp" name="name" id="f-name" maxlength="160" value="{{ old('name') }}" required></label>
        <label>بريدُه<input class="inp ltr" type="email" name="email" id="f-email" maxlength="190" value="{{ old('email') }}" required></label>
        <label>تخصّصُه<select class="inp" name="discipline" id="f-discipline" required><option value="">اختر</option>@foreach (AdviserEngagement::DISCIPLINES as $k => $n)<option value="{{ $k }}" @selected(old('discipline') === $k)>{{ $n }}</option>@endforeach</select></label>
        @if ($companies)<label>الشركة<select class="inp" name="company" id="f-company" required><option value="">اختر</option>@foreach ($companies as $k => $n)<option value="{{ $k }}" @selected(old('company') === (string) $k)>{{ $n }}</option>@endforeach</select></label>@endif
        <label>من<input class="inp mono" type="date" name="from" id="f-from" min="{{ $today->toDateString() }}" value="{{ old('from', $today->toDateString()) }}" required></label>
        <label>آخرُ يومٍ له<input class="inp mono" type="date" name="until" id="f-until" min="{{ $today->toDateString() }}" value="{{ old('until') }}" required></label>
        <label class="wide">العنوانُ الذي يراه<input class="inp" name="title" id="f-title" maxlength="200" value="{{ old('title') }}" required></label>
        <label class="wide">لماذا يحتاج هذه الأوراق؟ يقرؤه من يعتمد<input class="inp" name="purpose" id="f-purpose" maxlength="500" value="{{ old('purpose') }}" required></label>
    </div>
    <h3 class="av-h">الأوراق</h3>@include('law.advisers._pick')
    <p class="wq-do"><button class="btn p">اطلب الاعتماد</button></p>
</form>
@endsection
