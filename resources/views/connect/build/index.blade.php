@extends('layouts.app')
@section('title', 'كتابة الموصلات')
@section('content')
@php
    use App\Support\Connect\Build\Words;
    use App\Support\Connect\Shown\VersionPage;
    use App\Support\Platform\Counted;
@endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🧩</span><div><h2>كتابة الموصلات</h2><p>موصل لنظام ليس في الدليل: يكتبه شخص ويعتمده آخر، وبعدها يُقرأ به</p></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('connect.catalogue') }}">دليل المزودين</a>
</div>
@if (! $names)
    @include('partials.empty', $isOwner
        ? ['art' => 'locked', 'text' => 'لم تُفعَّل «كتابة الموصلات» لأي شركة بعد.', 'cta' => route('features.show', $feature), 'ctaLabel' => 'فعّلها لشركة']
        : ['art' => 'locked', 'text' => 'لم تُفعَّل «كتابة الموصلات» لأيٍّ من شركاتك بعد. التفعيل للمالك.'])
@else
@if ($drafts)
<h3 class="secttl">قيد الكتابة <span class="bdg">{{ count($drafts) }}</span></h3>
<div class="wf-crew" style="--do:120px">@foreach ($drafts as $d)
    <article><div><b>{{ $d->told['names']['ar'] ?? $d->key }}</b><small class="sub">{{ $names[$d->company_id] ?? '' }}</small></div><div><span class="bdg">{{ Words::of('came_from', $d->came_from) }}</span></div><div>{{ Counted::of(count((array) ($d->told['datasets'] ?? [])), 'kind') }}</div><div><a class="btn sm" href="{{ route('connectbuild.draft', $d->id) }}">{{ isset($keeps[$d->company_id]) ? 'أكمل' : 'افتح' }}</a></div></article>
@endforeach</div>
@endif

@if ($versions)
<h3 class="secttl">الموصلات المكتوبة هنا</h3>
@foreach ($versions as $those)
<section class="sl-src"><h3>{{ $those[0]['name'] }} <small class="sub">{{ $names[$those[0]['company_id']] ?? '' }}</small></h3>
    <dl>@foreach ($those as $v)<div><dt><a href="{{ route('connectbuild.version', $v['id']) }}">النسخة {{ $v['version'] }}</a></dt><dd><span class="bdg {{ $v['tone'] }}">{{ $v['said'] }}</span></dd></div>@endforeach</dl>
</section>
@endforeach
@elseif (! $drafts)<p class="tc-none">لم يُكتب موصل بعد. كثير من الأنظمة موجودة في <a href="{{ route('connect.catalogue') }}">الدليل</a>: ابحث فيه أولاً.</p>
@endif

@if ($keeps)
<section class="ai-form" id="begin" aria-labelledby="h-begin"><h3 id="h-begin">موصل جديد</h3>
    <form method="POST" action="{{ route('connectbuild.store') }}">@csrf
        <div class="row">
            <label>الشركة <select class="inp" name="company" required>@if (count($keeps) > 1)<option value="">اختر</option>@endif @foreach ($keeps as $id => $n)<option value="{{ $id }}" @selected(old('company') === $id)>{{ $n }}</option>@endforeach</select></label>
            <label>اسمه بالعربية <input class="inp" name="name_ar" value="{{ old('name_ar') }}" required maxlength="80"></label>
            <label>اسمه بالإنجليزية <input class="inp" name="name_en" value="{{ old('name_en') }}" required maxlength="80" dir="ltr"></label>
            <label>رمزه <input class="inp" name="name" value="{{ old('name') }}" required maxlength="26" dir="ltr" pattern="[a-z0-9][a-z0-9_]{1,25}" autocapitalize="off" spellcheck="false" placeholder="our_shop"><small>حروف لاتينية صغيرة وأرقام. لا يتغيّر بعدها</small></label>
            <label>يبدأ من <select class="inp" name="contract"><option value="">صفحة فارغة</option>@foreach ($contracts as $key => $n)<option value="{{ $key }}" @selected(old('contract') === $key)>{{ $n }}</option>@endforeach</select><small>العقود لنظام تملكه الشركة ويمكن أن يجيب بهذا الشكل</small></label>
        </div>
        <button class="btn p">ابدأ مسودة</button>
    </form>
</section>
@else<p class="tc-none">الكتابة لمن يدير الموصلات في شركة مفعّلة.</p>@endif
@endif
@endsection
