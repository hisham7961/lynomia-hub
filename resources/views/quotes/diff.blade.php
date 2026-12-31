@extends('layouts.app')
@section('title', 'مقارنة نسخ العرض')
@section('content')
<div class="lx-head" style="--mh:{{ hub_mod_look('quotes')['color'] }}">
    <span class="lx-ico">🔀</span><div><h2>ما تغيّر في العرض</h2><p><a href="{{ route('m.show', ['quotes', $q->id]) }}">{{ $q->doc_no }}</a>، النسخة الحالية {{ (int) $q->version }} مقابل {{ $baseVersion ?? '—' }}</p></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('m.show', ['quotes', $q->id]) }}">عودة للعرض</a>
</div>
@if ($versions->count() > 1)
<nav class="wq-vers" aria-label="قارِن بنسخة">@foreach ($versions->sortByDesc('version') as $v)@if ((int) $v->version < (int) $q->version)<a class="{{ $baseVersion === $v->version ? 'on' : '' }}" @if ($baseVersion === $v->version) aria-current="page" @endif href="{{ route('quotes.diff', ['id' => $q->id, 'v' => $v->version]) }}">نسخة {{ $v->version }}</a>@endif @endforeach</nav>
@endif
@if (empty($changes))
    <div class="wq-first"><span class="wq-env" aria-hidden="true"></span><p><b>لا فروق</b>لا فروقَ في الحقول التجاريّة{{ $masked ? ' التي تراها' : '' }} بين النسختين — أو لا نسخةَ سابقةٌ للمقارنة.</p></div>
@else
<ul class="wq-diff" aria-label="{{ count($changes) }} تغييرات">@foreach ($changes as $c)<li><h3>{{ $c['label'] }}</h3><del><small>قبل</small>{{ \Illuminate\Support\Str::limit($c['old'] ?: '—', 80) }}</del><ins><small>بعد</small>{{ \Illuminate\Support\Str::limit($c['new'] ?: '—', 80) }}</ins></li>@endforeach</ul>
<p class="wq-nil">على مستوى العرض (سعر، نطاق، حالة، صلاحية) من لقطات الحفظ.</p>
@endif
@if ($masked)<p class="wq-say">لا تُقارَن هنا حقولٌ محجوبة عن دورك: {{ implode('، ', $masked) }}.</p>@endif
@endsection
