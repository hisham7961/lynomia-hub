@extends('layouts.app')
@section('title', 'الخطة الاستراتيجية')
@section('content')
@php use App\Support\Insights\Strategy\PlanPage; @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🧭</span><div><h2>الخطة الاستراتيجية</h2><p>أين نحن منها اليوم، من سجلات الأهداف والمشاريع والمبيعات</p></div></div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ لها «الخطة الاستراتيجية» بعد. يُفعَّل لكلِّ شركةٍ من مركز القدرات.' : 'لم تُفعَّل الخططُ لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@if (count($companies) > 1)
<form method="GET" action="{{ route('strategy.index') }}" class="sl-ask" aria-label="اختيار الشركة"><input type="hidden" name="all" value="1">
    <label>الشركة <select class="inp" name="company" data-submit-on-change><option value="">{{ \App\Support\Access\OneCompany::all() }}</option>@foreach ($companies as $id => $c)<option value="{{ $id }}" @selected($id === $company)>{{ $c }}</option>@endforeach</select></label><button class="btn">عرض</button></form>
@endif
@forelse ($plans as $p)@php $n = $now[$p->id] ?? null; @endphp
<section class="sl-why"><header><h3><a href="{{ route('strategy.show', $p->id) }}">{{ $p->name }}</a></h3></header>
    <p class="sub">{{ $companies[$p->company_id] ?? '' }}، {{ PlanPage::PLAN[$p->state] }}@if ($n)، <bdi>{{ $n['version']->starts_on->toDateString() }}</bdi> إلى <bdi>{{ $n['version']->ends_on->toDateString() }}</bdi>@endif</p>
    @if ($n)<p>{{ $n['sentence'] }}</p>
        @if ($n['late'])<p><b>تأخر:</b> {{ implode('، ', array_slice($n['late'], 0, 5)) }}{{ count($n['late']) > 5 ? '، و' . (count($n['late']) - 5) . ' غيرها' : '' }}.</p>@endif
        @if ($p->state === 'in_force')<p class="wq-nil">@if ($n['due']['late'])<b>حان موعد المراجعة</b> (<bdi>{{ $n['due']['on'] }}</bdi>).@elseif ($n['due']['on'])المراجعة القادمة <bdi>{{ $n['due']['on'] }}</bdi>.@elseلم يُحدَّد موعدٌ للمراجعة القادمة.@endif</p>@endif
    @elseif (filled($p->ended_why))<p>{{ $p->ended_why }}</p>@endif
</section>
@empty
    @if (! $writable)@include('partials.empty', ['text' => 'لا خطةَ لهذه الشركة بعد.'])@endif
@endforelse
@if ($writable)
<section class="sl-next"><h3>{{ $plans->isEmpty() ? 'ابدأ خطة' : 'خطة أخرى' }}</h3><p>شركةٌ واحدة ومدة. تُكتب مسودةً، ولا تسري حتى يعتمدها شخصٌ لم يكتب فيها.</p>
    <form method="POST" action="{{ route('strategy.store') }}" class="sl-task">@csrf
        @if (count($writable) === 1)<input type="hidden" name="company" value="{{ array_key_first($writable) }}">@else<label>الشركة<select class="inp" name="company" required>@foreach ($writable as $id => $c)<option value="{{ $id }}" @selected(old('company', $company) === $id)>{{ $c }}</option>@endforeach</select></label>@endif
        <label>اسم الخطة<input class="inp" name="name" maxlength="200" value="{{ old('name', 'خطة ' . today()->year) }}" required></label>
        <label>من<input class="inp mono" type="date" name="starts_on" value="{{ old('starts_on', today()->startOfYear()->toDateString()) }}" required></label>
        <label>إلى<input class="inp mono" type="date" name="ends_on" value="{{ old('ends_on', today()->endOfYear()->toDateString()) }}" required></label>
        <button class="btn p">ابدأ الخطة</button></form></section>
@endif
@endif
@endsection
