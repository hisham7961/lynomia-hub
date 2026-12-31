@extends('layouts.app')
@section('title', $c['name'] . '، موظف رقمي')
@section('content')
<div class="tk-top"><h2>{{ $c['name'] }}</h2><p>موظف رقمي: {{ $c['role_label'] }} في {{ $c['company']['name'] }}@if ($c['office'])، {{ \App\Support\Ai\Workforce\Offices::called($c['office']['name']) }}@endif</p><a class="btn ghost sm" href="{{ route('ai.workforce') }}">كل الموظفين الرقميين</a></div>
@include('ai._sections')

@if ($model !== null)<p class="wf-warn">⚠️ لا يعمل الآن: {{ $model }}</p>@endif
@if ($c['hold'])@include('ai.workforce._hold', ['h' => $c['hold'], 'label' => $c['hold']['scope'] === 'deployment' ? $c['name'] : ($c['hold']['scope'] === 'office' ? \App\Support\Ai\Workforce\Offices::called((string) $c['hold']['office']) : $c['hold']['scope_label'])])
@elseif ($c['stopped_why'])<p class="wf-warn">⚠️ لا يعمل الآن: {{ $c['stopped_why'] }}</p>@endif

@if ($draft)
<section class="ai-form" aria-labelledby="ws-h0"><h3 id="ws-h0">شروط تنتظر الاعتماد، النسخة {{ $draft['number'] }}</h3>
    @include('ai.workforce._version', ['v' => $draft])
    @if ($draft['can_decide'])<div class="wf-foot">
        <form method="POST" action="{{ route('ai.workforce.decide', [$d->id, $draft['id']]) }}">@csrf<input type="hidden" name="decision" value="approve"><input type="hidden" name="seal" value="{{ $draft['seal'] }}"><button class="btn p">✓ اعتمد الشروط</button></form>
        <details><summary class="btn ghost">ارفضها</summary><form method="POST" action="{{ route('ai.workforce.decide', [$d->id, $draft['id']]) }}">@csrf<input type="hidden" name="decision" value="reject"><input class="inp" name="why" required maxlength="300" aria-label="سبب الرفض" placeholder="سبب الرفض"><button class="btn sm">أكّد الرفض</button></form></details></div>
    @else<p class="tk-hint">{{ $draft['why_not'] }}</p>@endif
</section>
@endif

@if ($mandate)@include('ai.workforce._mandate', ['m' => $mandate])@endif

@if ($c['can']['give'])
<section class="ai-form" aria-labelledby="ws-h1"><h3 id="ws-h1">أسند إليه مهمة</h3>
    <form method="POST" action="{{ route('ai.workforce.give', $d->id) }}">@csrf
        <label>المطلوب<input class="inp" name="title" required maxlength="300" value="{{ old('title') }}" placeholder="{{ $role['round'] ?? '' }}"></label>
        <label>تفصيل (اختياري)<textarea class="inp" name="what" rows="2" maxlength="4000">{{ old('what') }}</textarea></label>
        <div class="row">@if ($projects || $needsProject)<label>المشروع@unless ($needsProject) (اختياري)@endunless<select class="inp" name="project" @required($needsProject)><option value="">اختر</option>@foreach ($projects as $id => $n)<option value="{{ $id }}" @selected(old('project') === (string) $id)>{{ $n }}</option>@endforeach</select>@if (! $projects)<small>لا مشروع تراه في {{ $c['company']['name'] }}. أنشئ مشروعاً أو اطلب إضافتك إليه</small>@endif</label>@endif
            <label>الموعد (اختياري)<input class="inp" type="date" name="due" value="{{ old('due') }}"></label>
            <label>سقف كلفة هذه المهمة بالدولار (اختياري)<input class="inp ltr" name="cap" inputmode="decimal" maxlength="20" value="{{ old('cap') }}"><small>لا يرفع سقفَي شروطه</small></label></div>
        <div><button class="btn p">أسندها إليه</button></div></form></section>
@endif

<section class="ai-form" aria-labelledby="ws-h2"><h3 id="ws-h2">عمله</h3>
    @forelse ($runs as $r)
        @if ($loop->first)<ul class="wf-runs">@endif
        <li><span class="bdg {{ ['review' => 'wn', 'blocked' => 'bad', 'held' => 'wn', 'accepted' => 'ok'][$r['state']] ?? '' }}">{{ $r['state_label'] }}</span>
            <span>@if ($r['task_id'])<a href="{{ route('m.show', ['tasks', $r['task_id']]) }}#run-{{ $r['id'] }}">{{ $r['task'] }}</a>@else مهمة لا تراها @endif @if ($r['why'])<small>{{ $r['why'] }}</small>@endif</span>
            <small>الجولة {{ $r['round'] }}@if ($r['by_itself'])، بدأها بنفسه@endif، {{ \Illuminate\Support\Carbon::parse($r['at'])->diffForHumans() }}</small></li>
        @if ($loop->last)</ul>@endif
    @empty<p class="tk-hint">لم تُسند إليه مهمة بعد.</p>@endforelse
</section>

@if ($inForce)@include('ai.workforce._quality')@endif

@if ($inForce)
<section class="ai-form" aria-labelledby="ws-h3"><h3 id="ws-h3">شروطه السارية، النسخة {{ $inForce['number'] }}</h3>
    @include('ai.workforce._version', ['v' => $inForce])
    @if ($c['cost'])@include('ai.workforce._cost', ['m' => $c['cost']])@endif
</section>
@endif

@if ($c['can']['manage'] && $role)
<section class="ai-form"><details class="wf-role" @if (old('role') === $d->role_key) open @endif><summary><b>{{ $draft ? 'أعد كتابة المسودة' : 'غيّر شروطه' }}</b> <span>{{ $draft ? 'تعدّل النسخة ' . $draft['number'] . ' التي تنتظر الاعتماد' : 'تُكتب نسخة جديدة تنتظر الاعتماد' }}{{ $inForce ? '، والسارية باقية حتى تُعتمد' : '' }}</span></summary>
    <form method="POST" action="{{ route('ai.workforce.terms', $d->id) }}">@csrf<input type="hidden" name="role" value="{{ $d->role_key }}">
        @include('ai.workforce._terms', ['key' => $d->role_key, 'role' => $role, 'people' => [$d->company_id => $people], 'names' => [$d->company_id => $c['company']['name']], 'was' => $draft ?? $inForce])
        <div><button class="btn p">احفظ النسخة</button></div></form></details></section>
@endif

@if ($past)<details class="tk-more wf-more"><summary>نسخ سابقة</summary>@foreach ($past as $v)<p><b>النسخة {{ $v['number'] }}</b> ({{ $v['state'] === 'approved' ? 'اعتُمدت' : 'رُفضت' }}): {{ implode('، ', array_column($v['skills'], 'label')) }}. المسؤول {{ $v['responsible']['name'] }}، المستوى {{ $v['level'] }}، سقف الشهر {{ \App\Support\Ai\Workforce\Money::say($v['month_cap']) }}.@if ($v['note']) {{ $v['note'] }}@endif</p>@endforeach</details>@endif

<div class="wf-wide">@if ($c['can']['manage'] && $desks)<details class="wf-do"><summary class="btn ghost sm">انقله إلى مكتب</summary><form method="POST" action="{{ route('ai.workforce.move', $d->id) }}">@csrf<select class="inp" name="office" aria-label="المكتب"><option value="">بلا مكتب</option>@foreach ($desks as $id => $n)<option value="{{ $id }}" @selected($d->office_id === $id)>{{ $n }}</option>@endforeach</select><button class="btn sm">انقله</button></form></details>@endif
    @if ($c['can']['hold'])@include('ai.workforce._stop', ['scope' => 'deployment', 'id' => $d->id, 'label' => 'إيقاف'])@endif
    @if ($c['can']['manage'])<details class="wf-do"><summary class="btn ghost sm danger">أنهِ عمله نهائياً</summary><form method="POST" action="{{ route('ai.workforce.retire', $d->id) }}">@csrf<input class="inp" name="why" required maxlength="300" aria-label="سبب إنهاء العمل" placeholder="سبب إنهاء العمل"><button class="btn sm danger">أنهِ عمل {{ $c['name'] }}</button></form></details>@endif</div>
@endsection
