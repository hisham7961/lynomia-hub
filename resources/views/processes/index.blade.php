@extends('layouts.app')
@section('title', 'أين يقف العمل')
@section('content')
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">⏳</span><div><h2>أين يقف العمل</h2><p>كم يبقى العملُ في كلِّ مرحلة، من سجلات الشركة نفسِها</p></div></div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ لها «القيمة والعمليات» بعد. يُفعَّل لكلِّ شركةٍ من مركز القدرات.' : 'لم تُفعَّل القيمةُ والعمليات لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@include('processes._ask', ['to' => route('processes.index')])
@if (! $reads)
    @include('partials.empty', ['art' => 'locked', 'text' => 'يُحسب هذا من التذاكر والطلبات الواردة والمشتريات والموافقات والمهام، وحسابُك لا يقرأ أيّاً منها.'])
@elseif (! $processes)
    @include('partials.empty', ['text' => 'لا عملَ يقف في هذه الشركة، ولا شيءَ تحرّك في هذه المدة.'])
@else
@foreach ($processes as $p)<section class="sl-why" aria-labelledby="fl-{{ $p['module'] }}"><header><h3 id="fl-{{ $p['module'] }}"><a href="{{ route('processes.show', [$p['module'], 'company' => $company, 'days' => $days]) }}">{{ $p['name'] }}</a></h3><b>{{ $p['standing'] }}</b></header>
    <p class="sub">{{ $p['now'] }}@if ($p['where']) {{ $p['where'] }}@endif</p>
    @include('processes._stages', ['stages' => array_filter($p['stages'], fn (array $s) => $s['standing'] || $s['count'])])</section>@endforeach
<p class="wq-nil">الشريطُ كم بقي في المرحلة نصفُ ما خرج منها في هذه المدة، والعلامةُ مهلتُها إن حُدِّدت. ومرحلةٌ لم يمرَّ بها شيءٌ لا تُعرض. الأيامُ أيامُ تقويم، ومنها العطل. ولا يقول هذا لماذا وقف العمل.</p>
@endif
@endif
@endsection
