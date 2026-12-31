@extends('layouts.app')
@section('title', 'معرفة المكتب')
@section('content')
{{-- ما اعتُمد من قاعدة المعرفة ليقرأه الموظفون الرقميون، وإلى متى. المصدر: App\Support\Ai\Workforce\OfficeKnowledge --}}
<div class="tk-top"><h2>معرفة المكتب</h2><p>سياسات وأدلة يقرؤها الموظفون الرقميون بعد أن يعتمدها إنسان</p><a class="btn ghost sm" href="{{ route('ai.workforce') }}">كل الموظفين الرقميين</a></div>
@include('ai._sections')
@include('ai.workforce._company', ['to' => 'ai.workforce.knowledge'])

@if ($chosen)
<section class="ai-form" aria-labelledby="wk-h1"><h3 id="wk-h1">{{ $chosen['title'] }}</h3>
    <div class="wf-text">{{ $chosen['text'] }}</div>
    <form method="POST" action="{{ route('ai.workforce.knowledge.approve') }}">@csrf<input type="hidden" name="company" value="{{ $co }}"><input type="hidden" name="article" value="{{ $chosen['id'] }}"><input type="hidden" name="seal" value="{{ $chosen['seal'] }}">
        <div class="row"><label>يقرؤها<select class="inp" name="office">@if ($wide)<option value="">كل الموظفين الرقميين في {{ $companies[$co] }}</option>@endif @foreach ($offices as $id => $n)<option value="{{ $id }}" @selected(old('office') === $id)>{{ \App\Support\Ai\Workforce\Offices::called($n) }}</option>@endforeach</select></label>
            <label>تصلح حتى<input class="inp" type="date" name="until" required value="{{ old('until', now()->addMonths(6)->toDateString()) }}" max="{{ now()->addYear()->toDateString() }}"><small>سنة على الأكثر، ثم تُراجع</small></label></div>
        <div><button class="btn p">✓ اعتمدها كما قرأتها</button></div></form></section>
@elseif ($may)
<section class="ai-form" aria-labelledby="wk-h2"><h3 id="wk-h2">اعتمد مقالاً</h3>
    @if ($choices)<form method="GET" action="{{ route('ai.workforce.knowledge') }}"><input type="hidden" name="company" value="{{ $co }}">
        <label>من قاعدة المعرفة<select class="inp" name="article" required><option value="">اختر</option>@foreach ($choices as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></label>
        <div><button class="btn">اقرأه أولاً</button></div></form>
    @else<p class="tk-hint">لا مقال منشور في هذه الشركة كتبه غيرك. {{ hub_can(auth()->user(), 'kb', 'v') ? '' : 'وقاعدة المعرفة خارج صلاحيتك.' }}</p>@endif</section>
@endif

@if ($rows)
<section class="ai-form" aria-labelledby="wk-h3"><h3 id="wk-h3">المعتمد</h3>
    @foreach ($rows as $k)
    <div class="wf-role"><p><span class="bdg {{ $k['state'] === 'on' ? 'ok' : 'wn' }}">{{ $k['state'] === 'on' ? 'تُقرأ' : 'لا تُقرأ' }}</span> <a href="{{ route('m.show', ['kb', $k['article_id']]) }}"><b>{{ $k['title'] }}</b></a>
            {{ $k['office'] ? \App\Support\Ai\Workforce\Offices::called($k['office']) : 'كل الموظفين الرقميين' }}، حتى <span class="mono ltr">{{ $k['until'] }}</span>، اعتمدها {{ $k['by'] ?? 'غير معروف' }}</p>
        @if ($k['why'])<p class="wf-warn">⚠️ {{ $k['why'] }}. @if ($k['renew'])<a href="{{ route('ai.workforce.knowledge', ['company' => $co, 'article' => $k['article_id']]) }}">اقرأه واعتمده من جديد</a>@endif</p>@endif
        @if ($k['can'])<details class="wf-do"><summary class="btn ghost sm">اسحبها</summary><form method="POST" action="{{ route('ai.workforce.knowledge.withdraw', $k['id']) }}">@csrf<input class="inp" name="why" required maxlength="300" aria-label="سبب السحب" placeholder="سبب السحب"><button class="btn sm danger">أكّد السحب</button></form></details>@endif</div>
    @endforeach</section>
@elseif (! $chosen)
    @include('partials.empty', ['text' => $co === '' ? 'لا شركة تراها هنا.' : 'لا معرفة معتمدة تراها في هذه الشركة.'])
@endif
@endsection
