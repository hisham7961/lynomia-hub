@extends('layouts.app')
@section('title', 'قبل دخول دولة')
@section('content')
@php use App\Support\Law\Countries; use App\Support\Law\Rules\RuleKinds; @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🧭</span><div><h2>ما نحتاج أن نعرفه قبل دخول دولة</h2><p>من القواعد المعتمدة عندنا وحدَها. لا تقديرَ لكلفةٍ ولا لمدّة.</p></div><div class="spacer"></div><a class="btn ghost" href="{{ route('law.rules.packs') }}">القواعد القانونية</a></div>
<form method="GET" class="wq-invite"><label>الدولة<select class="inp" name="country" required><option value="">اختر</option>@foreach (Countries::NAMES as $k => $n)<option value="{{ $k }}" @selected($country === $k)>{{ $n }}</option>@endforeach</select></label><button class="btn p">اعرض</button></form>
@if ($name && ! $of)<p class="wq-say wn"><b>لا نعرف ما يلزم في {{ $name }}.</b> لا قواعدَ معتمدةً لها عندنا. اسأل مؤهَّلاً فيها قبل القرار.</p>
@elseif ($of)
<section class="sl-src lw-c"><h3>{{ $name }}</h3><p>{{ $of['coverage']->statement }}</p><p class="wq-say wn">لا نعرف عن: {{ $of['coverage']->outcome['lacks'] ?? '' }}.</p></section>
<section class="sl-src lw-c"><h3>ما يُجاب عنه أولاً</h3>
    @if ($of['asks'])<ul class="lw-l">@foreach ($of['asks'] as $label => $refs)<li class="lw-f"><div>{{ $label }}</div><small>تسأل عنه <bdi>{{ implode(', ', $refs) }}</bdi></small></li>@endforeach</ul>@else<p class="wq-nil">لا تسأل قواعدُها المعتمدةُ عن شيءٍ بعينه.</p>@endif</section>
<section class="sl-src lw-c"><h3>ما تقوله قواعدُها</h3>
    @if (! $of['rules'])<p class="wq-nil">لا قاعدةَ معتمدةً تسري اليوم. لا يعني هذا أن لا شيءَ يلزم.</p>@else<ul class="lw-l">@foreach ($of['rules'] as $x)@php $v = $x['version']; @endphp<li class="lw-f"><div><b><a href="{{ route('law.rules.version', $v->id) }}">{{ $v->title }}</a></b><small>{{ $v->statement }}</small><small>{{ $x['from'] }}</small>@if ($v->review_at)<small>تحتاج نظراً: {{ $v->review_why }}</small>@endif</div><small>{{ RuleKinds::label((string) $v->rule?->kind) }}، <bdi>{{ $v->rule?->ref() }}</bdi> نسخة {{ $v->no }}</small></li>@endforeach</ul>@endif</section>
<p class="wq-say">قواعدُ راجعها مؤهَّلٌ واعتمدها شخصٌ ثانٍ. ليست رأياً قانونياً، ولا تقول إنّ الدخولَ مسموح.</p>
@endif
@endsection
