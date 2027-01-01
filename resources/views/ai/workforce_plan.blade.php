@extends('layouts.app')
@section('title', 'خطة عمل')
@section('content')
{{-- طلبٌ واحدٌ وخطواتُه ومن يأخذها، ثم مسوداتُها جنباً إلى جنب. المصدر: App\Support\Ai\Workforce\Plans::show --}}
<div class="tk-top"><h2>{{ $p['playbook']['title'] ?? 'خطة عمل' }}</h2><p>{{ $p['company']['name'] }}، طلبها {{ $p['asked_by'] }}، <span class="mono ltr">{{ substr((string) $p['at'], 0, 10) }}</span></p></div>
@include('ai._sections')

<section class="ai-form"><p class="{{ $p['request'] === null ? 'tk-hint' : 'wf-text' }}">{{ $p['request'] ?? 'نص الطلب محجوب عنك' }}</p>
    <p class="tk-hint"><span class="bdg {{ ['proposed' => 'wn', 'given' => 'ok'][$p['state']] ?? '' }}">{{ $p['state_label'] }}</span>@if ($p['playbook']) {{ $p['playbook']['for'] }}. {{ $p['playbook']['chosen_by'] }}.@endif</p>
    @if ($p['never'])<p class="wf-warn">لن يفعل موظف رقمي: {{ implode('، ', $p['never']) }}. ينجزه إنسان بعد القراءة.</p>@endif
</section>

@if ($p['can']['change'] && ! $p['playbook'])
@include('ai.workforce._playbooks')
@endif

@if ($p['steps'])
<section class="ai-form" aria-labelledby="wp-h2"><h3 id="wp-h2">الخطوات @if ($p['state'] === 'given')<small>قُبل {{ $p['accepted'] }} من {{ $p['taken'] }}</small>@endif</h3>
    <ul class="wf-runs">@foreach ($p['steps'] as $s)<li><span>@if ($s['name'])<b>{{ $s['name'] }}</b>@elseif ($s['name_hidden'])<small>من بيده محجوب عنك</small>@else<span class="bdg wn">بلا أحد</span>@endif</span>
        <div>@if ($s['task_id'])<a href="{{ route('m.show', ['tasks', $s['task_id']]) }}">{{ $s['title'] }}</a>@else{{ $s['title'] }}@endif<small>{{ $s['why'] ?? $s['skill'] }}</small></div>
        @if ($s['round'])<span class="bdg {{ ['review' => 'wn', 'blocked' => 'bad', 'accepted' => 'ok'][$s['round']['state']] ?? '' }}">{{ $s['round']['state_label'] }}</span>@elseif (! $s['name'] && $s['optional'])<small>تمضي الخطة بلاها</small>@else<span></span>@endif</li>@endforeach</ul>
    @if ($p['can']['give'])
    <form method="POST" action="{{ route('ai.workforce.plans.give', $p['id']) }}">@csrf<input type="hidden" name="seal" value="{{ $p['seal'] }}">
        @if ($needsProject)<label>المشروع<select class="inp" name="project" required><option value="">اختر المشروع</option>@foreach ($projects as $id => $n)<option value="{{ $id }}" @selected(old('project') === $id)>{{ $n }}</option>@endforeach</select></label>@endif
        <div><button class="btn p">أسند الخطوات</button></div></form>
    @endif
</section>
@endif
@if ($p['can']['change'] && $p['why_not'] && $p['playbook'])<p class="wf-warn">⚠️ لا تُسند كما هي: {{ $p['why_not'] }}</p>@endif
@if ($p['can']['change'] && $p['playbook'])<details class="tk-more wf-more"><summary>ليس هذا ما أقصده</summary>@include('ai.workforce._playbooks')</details>@endif
@if ($p['can']['change'])<form method="POST" action="{{ route('ai.workforce.plans.drop', $p['id']) }}">@csrf<button class="btn ghost sm">اترك هذه الخطة</button></form>@endif

@foreach ($p['steps'] as $s)@if ($s['round'] && ($s['round']['draft'] !== null || $s['round']['hidden']))
<section class="ai-form"><h3>{{ $s['title'] }}</h3>@include('ai.workforce._run', ['r' => $s['round']])</section>@endif @endforeach
@endsection
