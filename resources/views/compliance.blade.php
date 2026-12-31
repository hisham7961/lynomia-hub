@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'الامتثال والالتزامات')
@section('content')
<div class="lx-head" style="--mh:{{ hub_mod_look('compliance')['color'] }}">
    <span class="lx-ico">⚖️</span>
    <div><h2>الامتثال والالتزامات</h2>@if ($pulse && ! $s)<p><b>{{ number_format($pulse['n']) }}</b> بند التزام@if ($pulse['late'] === null)، ومواعيد الاستحقاق {{ FieldMask::TEXT }}@else، <b class="{{ $pulse['late'] ? 'txt-bad' : '' }}">{{ $pulse['late'] }}</b> متأخر، <b>{{ $pulse['soon'] }}</b> خلال ٩٠ يوماً@endif</p>@elseif ($s)<p>الحالةُ تُحسب من الدليل وسريانه وموعده. لا رأيَ قانونيّاً هنا، والمواعيدُ كما كتبها أصحابُها.</p>@endif</div>
    <div class="spacer"></div>
    @unless ($s)<a class="btn ghost sm" href="{{ route('compliance.board', ['fresh' => 1]) }}">تحديث</a>@endunless
    @if (hub_can(auth()->user(), 'compliance', 'a'))<a class="btn p sm" href="{{ route('m.create', 'compliance') }}">＋ بند التزام</a>@endif
</div>

@if ($s)
@include('compliance._board')
@if ($old && $tab === 'week')<details class="wq-more"><summary>كلُّ الشركات بالمواعيد والحالات كما كُتبت</summary><p class="wq-nil">بلا نظرٍ في الدليل، فقد يخالف ما فوقه. وفيه الرسومُ القادمةُ وما لا سجلَّ له.</p>@include('compliance._radar')</details>@endif
@else
@include('compliance._radar')
@endif
@endsection
