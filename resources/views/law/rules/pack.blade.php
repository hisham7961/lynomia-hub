@extends('layouts.app')
@section('title', 'قواعد ' . $name)
@section('content')
@php
    use App\Models\{LawRuleVersion, LawSource}; use App\Support\Law\Rules\{RuleKinds, RuleScope}; use App\Support\Law\Sources\SourceWatch; use App\Support\Platform\Counted;
    $post = route('law.rules.act'); $drafts = \App\Support\Ai\Research\Law\LawDrafting::may(auth()->user()); $writes = RuleScope::writes(auth()->user()); $closes = $writes || RuleScope::qualification(auth()->user(), $p->country) !== null; $open = $coverage?->versions->first(fn ($v) => $v->isInForce($day));
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">⚖️</span><div><h2>قواعد {{ $name }}</h2><p>{{ $open ? 'يُحكم بما اعتُمد منها على الكيانات المسجَّلة في هذه الدولة.' : 'لا يُحكم بها حتى يُعتمد بيانُ ما تغطّيه.' }}</p></div><div class="spacer"></div><a class="btn ghost" href="{{ route('law.rules.packs') }}">كلُّ الدول</a></div>

<section class="sl-src lw-c"><h3>ما تغطّيه وما لا تغطّيه</h3>
    @if ($open)<p class="wq-say">{{ $open->statement }}</p><p class="wq-nil">لا تغطّي: {{ $open->outcome['lacks'] ?? '' }}</p>@endif
    @if ($coverage)<ul class="lw-l">@include('law.rules._versions', ['r' => $coverage, 'title' => 'بيان التغطية'])</ul>@endif</section>

<section class="sl-src lw-c"><h3>القواعد</h3>
    @if ($rules->isEmpty())<p class="wq-nil">لم تُكتب قاعدةٌ بعد.</p>
    @else<ul class="lw-l">@foreach ($rules as $r)@include('law.rules._versions', ['r' => $r, 'title' => null])@endforeach</ul>@endif
    @if ($writes)<details class="wq-more" @if (old('do') === 'rule') open @endif><summary>اكتب قاعدة</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="rule"><input type="hidden" name="pack" value="{{ $p->id }}">
        <label>نوعُها<select class="inp" name="kind" required><option value="">اختر</option>@foreach (array_diff_key(RuleKinds::KINDS, [RuleKinds::COVERAGE => 1]) as $k => $x)<option value="{{ $k }}">{{ $x['label'] }}</option>@endforeach</select></label><button class="btn p">ابدأ المسودة</button></form></details>@endif</section>

@if ($changes->isNotEmpty())@include('law.rules._changes')@endif

<section class="sl-src lw-c" id="sources"><h3>المصادر</h3>
    @if ($sources->isEmpty())<p class="wq-nil">لم يُسجَّل نصٌّ رسميٌّ بعد. لا تُوقَّع قاعدةٌ بلا مصدر.</p>
    @else<ul class="lw-l">@foreach ($sources as $x)<li class="lw-f" id="s-{{ $x->id }}"><div><b>{{ $x->title }}</b><small>{{ implode('، ', array_filter([LawSource::KINDS[$x->kind] ?? '', $x->reference, $x->issuer])) }}@if ($x->published_on)، نُشر <bdi>{{ $x->published_on->toDateString() }}</bdi>@endif</small>@if ($x->url)<small><a href="{{ $x->url }}" target="_blank" rel="noopener noreferrer nofollow"><bdi>{{ parse_url($x->url, PHP_URL_HOST) }}</bdi></a></small><small>{{ SourceWatch::say($watches[$x->id] ?? null, $held) }}</small>@if (isset($watches[$x->id]))@include('law.rules._watch', ['w' => $watches[$x->id], 'moved' => $moves[$x->id] ?? []])@endif @endif</div>
        <small>{{ isset($cited[$x->id]) ? 'تستند إليه ' . Counted::of($cited[$x->id], 'rule') : 'لم تستند إليه قاعدةٌ موقَّعة' }}
        @if ($writes && ! isset($cited[$x->id]))<details class="wq-more" @if (old('source') === $x->id) open @endif><summary>عدّله</summary>@include('law.rules._source', ['x' => $x])</details>@endif
        @if ($drafts && ($watches[$x->id] ?? null)?->read_at)<a class="btn sm ghost" href="{{ route('law.rules.drafting', ['source' => $x->id]) }}">اقترح مسوداتٍ من نصّه</a>@endif
        @if ($writes && $x->url)@php $on = ($watches[$x->id] ?? null)?->state === 'on'; @endphp
            @if ($on)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="look"><input type="hidden" name="source" value="{{ $x->id }}"><button class="btn sm ghost">اقرأها الآن</button></form>@endif
            <form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="watch"><input type="hidden" name="on" value="{{ $on ? 0 : 1 }}"><input type="hidden" name="source" value="{{ $x->id }}"><button class="btn sm ghost">{{ $on ? 'أوقف المتابعة' : 'تابع صفحتَه' }}</button></form>@endif</small></li>@endforeach</ul>@endif
    @if ($writes)<details class="wq-more" @if (old('do') === 'source' && ! old('source')) open @endif><summary>سجّل مصدراً</summary>@include('law.rules._source', ['x' => null])</details>@endif</section>
@endsection
