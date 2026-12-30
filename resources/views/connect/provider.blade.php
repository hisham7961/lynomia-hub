@extends('layouts.app')
@section('title', $p['name'].' · دليل المزودين')
@section('content')
@php
    use App\Support\Connect\Shown\Clock;
    use App\Support\Fabric\Datasets\Words;
    $c = $p['connect'];
    $seen = array_map(Words::dataset(...), $p['evidence']['datasets'] ?? []);
@endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🔌</span><div><h2>{{ $p['name'] }}</h2><p>{{ $p['area_said'] }}</p></div>
    <span class="bdg {{ $p['tone'] }}">{{ $p['said'] }}</span>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('connect.catalogue') }}">كل المزودين</a>
</div>

@if ($p['why'])<p class="wq-say wn">{{ $p['why'] }}</p>@endif
@if ($p['by_file'])<p class="wq-say">ما يقوله يمكن أن يدخل ملفاً: {{ implode('، ', $p['by_file']) }}.</p>@endif
@if ($p['state'] === 'fixture_tested')<p class="wq-say">جُرّب على ردود مُختلقة بشكل ردوده الموثقة. ولم يقرأ من هنا حساباً حقيقياً بعد: أول حساب تربطه وتؤكد ما قرأه هو ما يثبته.</p>@endif
@if ($seen)<p class="wq-say ok">قرأ حساباً لإحدى شركاتك وأكد شخص ما قُرئ: {{ implode('، ', $seen) }}@if ($p['evidence']['confirmed_at'] ?? null)، {{ Clock::at(\Illuminate\Support\Carbon::parse($p['evidence']['confirmed_at'])) }}@endif.</p>@endif

@if ($c)
@if ($p['can_be_connected'])
<section class="ai-form" id="start" aria-labelledby="h-start">
    <h3 id="h-start">ابدأ الربط</h3>
    @if ($keeps)
    <form method="POST" action="{{ route('connect.account.store') }}">@csrf<input type="hidden" name="provider" value="{{ $p['key'] }}">
        <div class="row">
            <label>الشركة <select class="inp" name="company" required>@if (count($keeps) > 1)<option value="">اختر</option>@endif @foreach ($keeps as $id => $n)<option value="{{ $id }}" @selected(old('company') === $id)>{{ $n }}</option>@endforeach</select><small>لمن الحساب. ويمكن أن يُسند ما فيه إلى شركات أخرى تديرها</small></label>
            <label>اسم الحساب عندكم <input class="inp" name="name" id="f-name" value="{{ old('name') }}" maxlength="120" required placeholder="{{ $p['name'] }}"></label>
            @include('connect._settings', ['fields' => $c['settings'], 'is' => [], 'isLoose' => true])
        </div>
        <button class="btn p">ابدأ</button>
        <p class="wq-nil">لا يُسأل المزود عن شيء بهذه الخطوة. المفتاح يأتي بعدها.</p>
    </form>
    @else<p class="tc-none">ربط الحسابات لمن يدير الموصلات في شركة مفعّلة.</p>@endif
</section>
@endif

<section class="sl-src" aria-labelledby="h-key">
    <h3 id="h-key">من أين يأتي المفتاح</h3>
    @include('connect._asks', ['asks' => $c, 'isBefore' => true])
</section>

<section class="tc-form" aria-labelledby="h-reads">
    <h3 id="h-reads">ما يُقرأ منه <small>قراءة فقط. لا يُكتب عنده شيء</small></h3>
    @foreach ($p['datasets'] as $d)
    <div class="sq"><div class="tc-spec">
        <div><h3>{{ $d['name'] }}</h3></div>
        <dl><div><dt>كم مرة</dt><dd>{{ $d['every'] }}</dd></div><div><dt>كيف يُعرف الجديد</dt><dd>{{ $d['new_by'] }}</dd></div><div><dt>إلى أين يعود</dt><dd>{{ $d['goes_back'] }}</dd></div></dl></div>
        @if ($d['untold'])<p class="sl-notes">لا يقول: {{ implode('، ', $d['untold']) }}.</p>@endif
    </div>
    @endforeach
</section>

@if ($p['gaps'])
<section class="sl-src" aria-labelledby="h-gaps"><h3 id="h-gaps">ما لا يقوله المزود</h3>
    <ul class="sl-notes">@foreach ($p['gaps'] as $gap)<li>{{ $gap }}</li>@endforeach</ul>
    <p class="tc-none">يبقى مجهولاً في الأرقام ولا يُحسب صفراً.</p></section>
@endif

<section class="sl-src" aria-labelledby="h-terms"><h3 id="h-terms">الحدود والمراجع</h3><dl>
    <div><dt>الكلفة</dt><dd>{{ $p['costs']['ar'] ?? 'سؤاله لا يكلّف شيئاً.' }}</dd></div>
    <div><dt>أسئلة في اليوم</dt><dd>{{ $p['a_day'] ? number_format($p['a_day']).' على الأكثر' : 'لا حد مكتوب لديه' }}</dd></div>
    <div><dt>وثائقه</dt><dd>@foreach ($p['documents'] as $name => $at)<a href="{{ $at }}" target="_blank" rel="noopener noreferrer"><bdi dir="ltr">{{ $name }}</bdi></a>@if (! $loop->last)، @endif @endforeach @if ($p['read_on'])<small>قُرئت في <bdi dir="ltr">{{ $p['read_on'] }}</bdi></small>@endif</dd></div>
</dl></section>
@endif
@endsection
