@extends('layouts.app')
@section('title', 'مهارات الموظفين الرقميين')
@section('content')
{{-- ما يقرؤون به ومن يستعمله، وإيقافُ مهارةٍ لشركة. وشهاداتُ الناس في وحدة «المهارات» لا هنا. المصدر: App\Support\Ai\Workforce\SkillBook --}}
<div class="tk-top"><h2>مهارات الموظفين الرقميين</h2><p>يقرأ كل منهم بصلاحية الشخص المسؤول عنه، لا أكثر</p><a class="btn ghost sm" href="{{ route('ai.workforce') }}">كل الموظفين الرقميين</a></div>
@include('ai._sections')

@include('ai.workforce._company', ['to' => 'ai.workforce.skills'])
@if (! $skills)
    @include('partials.empty', ['text' => 'لا شركة تراها هنا. تُفعَّل قدرة «الموظفون الرقميون» لكل شركة من مركز القدرات.'])
@else
<section class="ai-form" aria-label="المهارات القائمة">
    @foreach ($skills as $s)
    <details class="wf-role"><summary><b>{{ $s['label'] }}</b> @if ($s['stopped'])<span class="bdg bad">موقوفة</span>@endif
            @if ($s['used_by'])<span>يعمل بها {{ implode('، ', array_column($s['used_by'], 'name')) }}</span>@endif</summary>
        <p>تقرأ: {{ implode('، ', $s['reads']) ?: 'ما يملكه القارئ وحده' }}. {{ $s['yours'] ? 'تراها أنت.' : $s['lacks'] . '.' }}</p>
        @unless ($s['used_by'])<p class="tk-hint">لا يعمل بها أحد ممن تراهم.</p>@endunless
        @if ($s['used'])<p class="tk-hint">قُرئ بها {{ \App\Support\Platform\Counted::of($s['used'], 'time') }} في 30 يوماً@if ($s['empty'])، منها {{ \App\Support\Platform\Counted::of($s['empty'], 'time') }} بلا نتيجة@endif، آخرها <span class="mono ltr">{{ $s['last'] }}</span></p>@endif
        @if ($s['stopped'])<p class="wf-warn">أوقفها {{ $s['stopped']['by'] ?? 'غير معروف' }} في <span class="mono ltr">{{ substr((string) $s['stopped']['at'], 0, 10) }}</span>: {{ $s['stopped']['why'] }}</p>@endif
        @if ($decides)<form method="POST" action="{{ $s['stopped'] ? route('ai.workforce.skills.lift', [$co, $s['key']]) : route('ai.workforce.skills.stop', [$co, $s['key']]) }}">@csrf
            <div class="row"><label>{{ $s['stopped'] ? 'سبب إعادتها' : 'سبب الإيقاف' }}<input class="inp" name="why" required maxlength="300"></label></div>
            <div><button class="btn sm {{ $s['stopped'] ? '' : 'danger' }}">{{ $s['stopped'] ? 'أعدها' : 'أوقفها في ' . $companies[$co] }}</button></div></form>@endif
    </details>
    @endforeach
</section>
@endif

<details class="tk-more wf-more"><summary>مهارات لم تأتِ بعد، وما ينقص كلاً منها</summary>
    <ul class="wf-roles">@foreach ($missing as $name => $lacks)<li><b>{{ $name }}</b> ينقصها: {{ $lacks }}</li>@endforeach</ul></details>
@endsection
