@extends('layouts.app')
@section('title', 'الامتثال وأثره')
@section('content')
<div class="lx-head" style="--mh:{{ hub_mod_look('compliance')['color'] }}">
    <span class="lx-ico">⚖️</span>
    <div><h2>الامتثال وأثره</h2>@if ($pulse && ! $s)<p><b>{{ number_format($pulse['n']) }}</b> بند التزام، <b class="{{ $pulse['late'] ? 'txt-bad' : '' }}">{{ $pulse['late'] }}</b> متأخر، <b>{{ $pulse['soon'] }}</b> خلال ٩٠ يوماً</p>@elseif ($s)<p>الحالةُ تُحسب من الدليل وسريانه وموعده. لا رأيَ قانونيّاً هنا، والمواعيدُ كما كتبها أصحابُها.</p>@endif</div>
    <div class="spacer"></div>
    @unless ($s)<a class="btn ghost sm" href="{{ route('compliance.board', ['fresh' => 1]) }}">تحديث</a>@endunless
    @if (hub_can(auth()->user(), 'compliance', 'a'))<a class="btn p sm" href="{{ route('m.create', 'compliance') }}">＋ بند التزام</a>@endif
</div>

@if ($s)
@include('compliance._board')
@if ($old && $tab === 'week')<details class="wq-more"><summary>الرادارُ من الحالات المكتوبة، لكلِّ الشركات</summary><p class="wq-nil">كما كان قبل حساب الحالة من الدليل، ومعه الرسومُ وما لا سجلَّ له.</p>@include('compliance._radar')</details>@endif
@else
@include('compliance._radar')
@endif
@endsection
