@extends('layouts.app')
@section('title', 'الموصلات')
@section('content')
@php
    use App\Support\Connect\Said;
    use App\Support\Connect\Shown\Clock;
    // الشركةُ المعروضةُ وحدَها: منها يُوقَف. وحين تُعرض أكثرُ من واحدة تُختار أوّلاً
    $one = $pick !== '' ? $pick : (count($names) === 1 ? (string) array_key_first($names) : null);
    $isMany = count($names) > 1 && $pick === '';
@endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🔌</span><div><h2>الموصلات</h2><p>ما يُقرأ لشركاتك من المتاجر والإعلانات والدفع والشحن، وحاله الآن</p></div>
    <div class="spacer"></div>
    <a class="btn {{ $keeps ? 'p' : 'ghost' }} sm" href="{{ route('connect.catalogue') }}">{{ $keeps ? 'اربط حساباً' : 'دليل المزودين' }}</a>
</div>
<div class="wq-case">
@if (! $names)
    @include('partials.empty', $isOwner
        ? ['art' => 'locked', 'text' => 'لم تُفعَّل «مصادر الشركة» لأي شركة بعد. فعّلها لشركة ثم اربط حسابها هنا.', 'cta' => route('features.show', \App\Support\Fabric\FactScope::FEATURE), 'ctaLabel' => 'فعّلها لشركة']
        : ['art' => 'locked', 'text' => 'لم تُفعَّل «مصادر الشركة» لأيٍّ من شركاتك بعد. التفعيل للمالك.'])
@else
@if (count($names) > 1)
<form method="GET" action="{{ route('connect.index') }}" class="sl-ask" aria-label="اختيار الشركة">
    <label>الشركة <select class="inp" name="company" data-submit-on-change><option value="">{{ \App\Support\Access\OneCompany::all() }}</option>@foreach ($names as $id => $n)<option value="{{ $id }}" @selected($id === $pick)>{{ $n }}</option>@endforeach</select></label>
    <button class="btn">اعرض</button>
</form>
@endif

<div id="stops">
@foreach ($stops as $stop)@include('connect._stop')@endforeach
</div>

@if (! $waiting && ! $rest && ! $ended)
    @include('partials.empty', $keeps
        ? ['text' => 'لم يُربط حساب بعد. اختر مزوداً من الدليل، وستُقاد خطوة خطوة.', 'cta' => route('connect.catalogue'), 'ctaLabel' => 'افتح الدليل']
        : ['text' => 'لم يُربط حساب بعد.'])
@endif

@if ($waiting)
<h3 class="secttl">ينتظر خطوة <span class="bdg">{{ count($waiting) }}</span></h3>
<div class="wf-crew" style="--do:140px">@foreach ($waiting as $c)@include('connect._row')@endforeach</div>
@endif

@foreach ($rest as $area => $those)
<h3 class="secttl">{{ Said::of('area', $area) }}</h3>
<div class="wf-crew" style="--do:140px">@foreach ($those as $c)@include('connect._row')@endforeach</div>
@endforeach

@if ($hosts)
<section class="tc-form" id="hosts" aria-labelledby="h-hosts">
    <h3 id="h-hosts">خوادم تنتظر شخصاً ثانياً <small>كتب أحدكم اسم خادم باليد. لا يُرسل إليه شيء قبل أن يعتمده غيره.</small></h3>
    @foreach ($hosts as $h)@include('connect._host')@endforeach
</section>
@endif

@if ($stoppable)
@php $mine = $one === null ? [] : array_values(array_filter($stoppable, static fn ($c) => $c->company === $one)); @endphp
<section class="ai-form" id="stop" aria-labelledby="h-stop"><h3 id="h-stop">أوقف القراءة</h3>
    <p class="tc-none">ما يُقرأ الآن يقف عند صفحته، وما قُرئ يبقى. وتستمر القراءة من حيث وقفت حين يُرفع الإيقاف.</p>
    @if ($mine)
    <details class="wq-more" @if (old('what')) open @endif><summary>في {{ $names[$one] }}</summary>
    <form method="POST" action="{{ route('connect.stop') }}" class="wq-invite">@csrf<input type="hidden" name="company" value="{{ $one }}">
        <label>ماذا يُوقَف <select class="inp" name="what" required><option value="">اختر</option>
            <option value="company" @selected(old('what') === 'company')>كل ما يُقرأ لهذه الشركة</option>
            <optgroup label="مجال">@foreach (array_unique(array_map(static fn ($c) => $c->area, $mine)) as $area)<option value="area:{{ $area }}" @selected(old('what') === "area:{$area}")>{{ Said::of('area', $area) }}</option>@endforeach</optgroup>
            <optgroup label="مزود">@foreach (array_column($mine, 'provider', 'providerKey') as $key => $name)<option value="provider:{{ $key }}" @selected(old('what') === "provider:{$key}")>{{ $name }}</option>@endforeach</optgroup>
            <optgroup label="حساب">@foreach ($mine as $c)<option value="account:{{ $c->account }}" @selected(old('what') === "account:{$c->account}")>{{ $c->name }}</option>@endforeach</optgroup>
        </select></label>
        <label>السبب <input class="inp" name="why" value="{{ old('why') }}" required maxlength="300"></label>
        <label>حتى يوم <input class="inp" type="date" name="until" value="{{ old('until') }}" min="{{ now()->toDateString() }}"><small>اتركه فارغاً ليبقى حتى يرفعه أحد</small></label>
        <button class="btn danger">أوقف القراءة</button>
    </form></details>
    @elseif ($isMany)<p class="tc-none">لإيقاف شيء في شركة واحدة اخترها من الأعلى أولاً.</p>@endif
    @if ($isOwner)
    <details class="wq-more"><summary>لكل الشركات</summary>
    <form method="POST" action="{{ route('connect.stop.everywhere') }}" class="wq-invite" data-confirm="توقف القراءة لكل الشركات">@csrf
        <label>ماذا يُوقَف <select class="inp" name="provider"><option value="">كل المزودين</option>@foreach (array_column($stoppable, 'provider', 'providerKey') as $key => $name)<option value="{{ $key }}">{{ $name }} وحده</option>@endforeach</select></label>
        <label>السبب <input class="inp" name="why" required maxlength="300"></label>
        <label>حتى يوم <input class="inp" type="date" name="until" min="{{ now()->toDateString() }}"><small>اختياري</small></label>
        <button class="btn danger">أوقف كل الشركات</button>
    </form></details>
    @endif
</section>
@endif
@if ($ended)
<details class="wq-more"><summary>ما انتهى ({{ count($ended) }})</summary>
    <div class="wf-crew" style="--do:140px">@foreach ($ended as $c)@include('connect._row')@endforeach</div>
</details>
@endif
@if (\App\Support\Sources\MirrorScope::denied(auth()->user()) === null)<p class="tc-none">أودو يُقرأ من شاشته: <a href="{{ route('sources.quality') }}">جودة المصادر</a>.</p>@endif
@endif
</div>
@endsection
