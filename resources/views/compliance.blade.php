@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'الامتثال وأثره')
@section('content')
<div class="lx-head" style="--mh:{{ hub_mod_look('compliance')['color'] }}">
    <span class="lx-ico">⚖️</span>
    <div><h2>الامتثال وأثره</h2>@if ($pulse)<p><b>{{ number_format($pulse['n']) }}</b> بند التزام@if ($pulse['late'] === null)، ومواعيد الاستحقاق {{ FieldMask::TEXT }}@else، <b class="{{ $pulse['late'] ? 'txt-bad' : '' }}">{{ $pulse['late'] }}</b> متأخر، <b>{{ $pulse['soon'] }}</b> خلال ٩٠ يوماً@endif</p>@endif</div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('compliance.board', ['fresh' => 1]) }}">تحديث</a>
    @if (hub_can(auth()->user(), 'compliance', 'a'))<a class="btn p sm" href="{{ route('m.create', 'compliance') }}">＋ بند التزام</a>@endif
</div>

<div class="wq-duty">
<section>
    <header class="wq-h"><h3>ما بدأ وقتُ العمل عليه <small>{{ $pulse && $pulse['late'] === null ? 'محجوب' : count($radar) }}</small></h3><small>من مهلة إجراء النوع، لا من يوم الاستحقاق</small></header>
    <ol class="wq-notes">
    @forelse ($radar as $r)
        <li class="{{ $r['days'] < 0 ? 'late' : 'soon' }}">
            <time datetime="{{ substr((string) $r['due'], 0, 10) }}"><b>{{ abs($r['days']) }}</b>{{ $r['days'] < 0 ? 'يوم تأخير' : 'يوم باقٍ' }}<small class="mono">{{ substr((string) $r['due'], 0, 10) }}</small></time>
            <div><a href="{{ route('m.show', ['compliance', $r['id']]) }}">{{ \Illuminate\Support\Str::limit($r['title'], 66) }}</a>
                <p>{{ $r['kind'] }}@if ($r['authority'])، {{ $r['authority'] }}@endif @if ($r['company'])، {{ $r['company'] }}@endif</p>
                <p>{{ $r['act'] }}، {{ $r['owner'] ? 'المسؤول: ' . $r['owner'] : 'بلا مالك' }}@if ($r['fee'])، رسوم {{ number_format($r['fee'], 0) }}@endif</p></div>
            {{-- الأثر: هذا ما يجعل التاريخ قراراً --}}
            <p class="wq-if"><small>إن تُرك</small>{{ $r['impact'] }}</p>
        </li>
    @empty
        <li class="z">{{ $pulse && $pulse['late'] === null ? 'الرادار من تاريخ الاستحقاق والحالة، وأحدهما محجوب عن دورك.' : 'لا بندَ دخل مهلة إجرائه — والرادار يبدأ قبل الموعد بمهلة كل نوع.' }}</li>
    @endforelse
    </ol>
</section>
<aside>
    @if ($pulse && $pulse['fees90'] !== null)
        <div class="wq-fee"><small>رسوم التسعين يوماً</small><b>{{ number_format($pulse['fees90'], 0) }}</b><span>{{ $pulse['cur'] }}، تدفّقٌ يُخطَّط له</span></div>
    @endif
    {{-- الغائب أخطر من المتأخر: ما لا سجلَّ له لا يحمرّ صفُّه لأنه لا صفَّ له --}}
    @if (count($missing))
        <h3>متوقَّعة ولا سجلَّ لها</h3><p class="wq-nil">لا تُفحَص ولا يُنبَّه عنها ما دامت غائبة.</p>
        <ul class="wq-holes">@foreach ($missing as $m)<li><b>{{ $m['company'] }}</b>@foreach ($m['gaps'] as $g)<span>{{ $g }}</span>@endforeach</li>@endforeach</ul>
    @endif
    @if (count($gaps))
        <h3>ثغراتٌ في السجل نفسه <small>{{ count($gaps) }}</small></h3>
        <ul class="wq-fix">@foreach ($gaps as $g)<li><a href="{{ route('m.show', ['compliance', $g['id']]) }}">{{ \Illuminate\Support\Str::limit($g['title'], 66) }}</a><small>{{ $g['kind'] }}: {{ $g['why'] }}</small></li>@endforeach</ul>
    @endif
</aside>
</div>
@endsection
