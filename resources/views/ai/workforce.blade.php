@extends('layouts.app')
@section('title', 'الموظفون الرقميون')
@section('content')
{{-- من هم، ومن المسؤول، وماذا يعملون الآن، وما ينتظر إنساناً، وكم كلّفوا، والإيقاف. المصدر: App\Support\Ai\Workforce\Board --}}
<div class="tk-top"><h2>الموظفون الرقميون</h2><p>يقرؤون ويكتبون مسودات، والقرار لإنسان</p><a class="btn ghost sm" href="{{ route('ai.workforce.skills') }}">مهاراتهم</a><a class="btn ghost sm" href="{{ route('ai.workforce.knowledge') }}">معرفتهم</a></div>
@include('ai._sections')

@if ($model !== null)<p class="wf-warn">⚠️ لا يعملون الآن: {{ $model }}</p>@endif
@foreach ($holds as $h)@include('ai.workforce._hold', ['h' => $h, 'label' => $h['scope'] === 'company' ? 'عمل الموظفين الرقميين في ' . $h['company'] : ($h['scope'] === 'office' ? \App\Support\Ai\Workforce\Offices::called((string) $h['office']) : 'عمل كل الموظفين الرقميين')])@endforeach

@if ($waiting)
<section class="wf-wait" aria-labelledby="wf-h1"><h3 id="wf-h1">ينتظر قرارك <b>{{ count($waiting) }}</b></h3>
    <ul>@foreach ($waiting as $w)@if ($loop->iteration === 13)</ul><details><summary>بقيّتها {{ count($waiting) - 12 }}</summary><ul>@endif<li><a href="{{ $w['task_id'] ? route('m.show', ['tasks', $w['task_id']]) . '#run-' . $w['run_id'] : route('ai.workforce.show', $w['deployment_id']) }}">{{ $w['title'] ?? 'مهمة لا تراها' }}</a>
        <span>{{ $w['name'] }}: {{ $w['label'] }}@if ($w['why']). {{ $w['why'] }}@endif</span></li>@endforeach</ul>@if (count($waiting) > 12)</details>@endif</section>
@endif

@if ($employees)@include('ai.workforce._day')@endif

@if ($planIn)
<section class="ai-form" aria-labelledby="wf-h4"><h3 id="wf-h4">اطلب عملاً كاملاً</h3>
    <form method="POST" action="{{ route('ai.workforce.plans.ask') }}">@csrf
        <label>المطلوب<textarea class="inp" name="request" rows="2" required maxlength="{{ \App\Support\Ai\Workforce\Plans::MAX_REQUEST }}" placeholder="مثال: راجع نهاية الشهر وقل ما بقي مفتوحاً">{{ old('request') }}</textarea></label>
        @if (count($planIn) > 1)<label>الشركة<select class="inp" name="company">@foreach ($planIn as $id => $c)<option value="{{ $id }}" @selected($id === old('company'))>{{ $c }}</option>@endforeach</select></label>
        @else<input type="hidden" name="company" value="{{ array_key_first($planIn) }}">@endif
        <div><button class="btn p">اعرض الخطة</button> <small class="tk-hint">يُقسم على من عندك، ولا يبدأ شيء حتى تُسنده.</small></div></form>
    @if ($plans)<ul class="wf-runs">@foreach ($plans as $x)<li><span class="bdg {{ $x['state'] === 'proposed' ? 'wn' : '' }}">{{ $x['state_label'] }}</span><a href="{{ route('ai.workforce.plans.show', $x['id']) }}">{{ $x['title'] ?? $x['request'] ?? 'خطة عمل' }}</a><small class="mono ltr">{{ substr((string) $x['at'], 0, 10) }}</small></li>@endforeach</ul>@endif
</section>
@endif

@if (! $employees)
    @include('partials.empty', ['text' => $companies ? 'لا موظف رقمي بعد. اختر دوراً أدناه واكتب شروطه، ثم يعتمدها غيرك.' : 'لا موظف رقمي تراه. تُفعَّل قدرة «الموظفون الرقميون» لكل شركة من مركز القدرات، ثم يكتب شروطَهم من يدير مركز الذكاء.'])
@else
<div class="wf-crew">
    @foreach ($employees as $e)
    <article class="{{ $e['state'] !== 'active' || $e['hold'] || $e['stopped_why'] ? 'off' : '' }}">
        <div class="who"><h3><a href="{{ route('ai.workforce.show', $e['id']) }}">{{ $e['name'] }}</a></h3><p>{{ $e['role_label'] }}، {{ $e['company']['name'] }}@if ($e['office'])، {{ \App\Support\Ai\Workforce\Offices::called($e['office']['name']) }}@endif</p>
            <small>المسؤول: {{ $e['responsible']['name'] ?? 'لا أحد حتى تُعتمد شروطه' }}</small></div>
        <div class="now">
            @if ($e['hold'])<b>موقوف</b><small>{{ $e['hold']['why'] }}</small>
            @elseif ($e['state'] !== 'active')<b>{{ $e['state_label'] }}</b>
            @elseif ($e['stopped_why'])<b>لا يعمل الآن</b><small>{{ $e['stopped_why'] }}</small>
            @elseif ($e['now'])<b>{{ $e['now']['state_label'] }}</b><small>@if ($e['now']['task_id'])<a href="{{ route('m.show', ['tasks', $e['now']['task_id']]) }}">{{ $e['now']['task'] }}</a>@else مهمة لا تراها @endif</small>
            @else<b>لا عمل بيده</b>@endif
            @if ($e['waiting'])<a class="bdg wn" href="{{ route('ai.workforce', ['list' => 'waits', 'who' => $e['id']]) }}#day">ينتظر إنساناً: {{ $e['waiting'] }}</a>@endif
        </div>
        @if ($e['cost'] && $e['state'] !== 'draft')@include('ai.workforce._cost', ['m' => $e['cost']])@else<div></div>@endif
        <div class="do">@if ($e['can']['hold'])@include('ai.workforce._stop', ['scope' => 'deployment', 'id' => $e['id'], 'label' => 'إيقاف'])@endif</div>
    </article>
    @endforeach
</div>
@if ($can_stop)<div class="wf-wide"><span>إيقاف أوسع:</span>@foreach ($can_stop as $s)@include('ai.workforce._stop', ['scope' => $s['scope'], 'id' => $s['company_id'], 'label' => $s['label']])@endforeach</div>@endif
@endif

@include('ai.workforce._offices')

@if ($month && $month['rows'])
<details class="tk-more wf-more"><summary>الكلفة هذا الشهر: {{ \App\Support\Ai\Workforce\Money::say($month['total']['spent']) }}</summary>
    <table class="tbl"><thead><tr><th>الموظف الرقمي</th><th>الكلفة</th><th>النداءات</th></tr></thead><tbody>
    @foreach ($month['rows'] as $m)<tr><td>@if ($m['id'])<a href="{{ route('ai.workforce.show', $m['id']) }}">{{ $m['name'] }}</a>@else{{ $m['name'] }}@endif</td>
        <td>{{ \App\Support\Ai\Workforce\Money::say($m['spent']) }}@if ($m['unknown']) <small>ومعها {{ \App\Support\Platform\Counted::of($m['unknown'], 'call') }} بكلفة غير معلومة</small>@endif</td><td>{{ $m['calls'] }}</td></tr>@endforeach</tbody>
        <tfoot><tr><th>المجموع</th><td>{{ \App\Support\Ai\Workforce\Money::say($month['total']['spent']) }}</td><td>{{ $month['total']['calls'] }}</td></tr></tfoot></table>
    @if ($month['offices'])<p>حسب المكتب: @foreach ($month['offices'] as $m){{ $m['name'] }} {{ \App\Support\Ai\Workforce\Money::say($m['spent']) }}@unless ($loop->last)، @endunless @endforeach</p>@endif</details>
@endif

@if ($companies)
<section class="ai-form" id="new" aria-labelledby="wf-h2"><h3 id="wf-h2">موظف رقمي جديد@if ($role): {{ $role['title'] }}@endif</h3>
    @if ($role)<p class="tk-hint">{{ $role['about'] }}</p>
    <div class="wf-role"><form method="POST" action="{{ route('ai.workforce.store') }}">@csrf<input type="hidden" name="role" value="{{ $roleKey }}">
        <div class="row"><label>اسمه<input class="inp" name="name" required maxlength="80" value="{{ old('name', $role['title']) }}"></label>
            <label>الشركة<select class="inp" name="company">@foreach ($companies as $id => $c)<option value="{{ $id }}" @selected($id === $company)>{{ $c }}</option>@endforeach</select></label>
            @if ($offices)<label>المكتب (اختياري)<select class="inp" name="office"><option value="">بلا مكتب</option>@foreach ($offices as $o)<option value="{{ $o['id'] }}" @selected(old('office') === $o['id'])>{{ $o['name'] }}، {{ $o['company']['name'] }}</option>@endforeach</select></label>@endif</div>
        @include('ai.workforce._terms', ['key' => $roleKey, 'role' => $role, 'people' => $people, 'names' => $companies])
        <div><button class="btn p">اكتب شروطه</button></div></form></div>
    @endif
    @foreach (\App\Support\Ai\Workforce\Roles::DIVISIONS as $div => $divName)
    @php $of = array_filter($roles, fn (array $r) => $r['division'] === $div); @endphp
    @if ($of)<details class="wf-role"><summary><b>{{ $divName }}</b> <span>{{ implode('، ', array_column($of, 'title')) }}</span></summary>
        <ul class="wf-roles">@foreach ($of as $key => $r)<li><a href="{{ route('ai.workforce', ['role' => $key]) }}#new">{{ $r['title'] }}</a> {{ $r['about'] }}</li>@endforeach</ul></details>@endif
    @endforeach
    <details class="wf-role"><summary><b>أدوار مطفأة</b> <span>{{ \App\Support\Platform\Counted::of(count($rolesOff), 'role') }}، ومع كل منها ما ينقصه</span></summary>
        <ul class="wf-roles">@foreach ($rolesOff as $r)<li><b>{{ $r['title'] }}</b> ينقصه: {{ $r['lacks'] }}</li>@endforeach</ul></details>
</section>
@endif

<details class="tk-more wf-more"><summary>ما لا يفعله موظف رقمي أبداً</summary><p>{{ implode('، ', \App\Support\Ai\Workforce\Acts::NEVER) }}.</p>
    <p>هذه القائمة ثابتة، ولا يغيّرها أن يملك الشخص المسؤول شيئاً منها. وتُفحص صلاحية المسؤول والشروط والإيقاف قبل كل خطوة.</p></details>
@endsection
