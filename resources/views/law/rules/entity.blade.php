@extends('layouts.app')
@section('title', 'القواعد: ' . $name)
@section('content')
@php
    use App\Support\Law\Rules\{RuleKinds, RuleScope, RuleValue, RuleWords, Verdicts};
    $tone = ['yes' => 'wn', 'no' => '', 'unknown' => '', 'hidden' => '']; $country = $of['country'] ? Verdicts::country($of['country']) : null; $reads = RuleScope::reads(auth()->user());
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">⚖️</span><div><h2>{{ $name }}</h2><p>ما تقوله القواعدُ المعتمدةُ{{ $country ? ' في ' . $country : '' }} عن هذا الكيان، في <bdi>{{ $of['day'] }}</bdi>.</p></div><div class="spacer"></div><a class="btn ghost" href="{{ route('law.entity', $e->id) }}">عُد إلى الملفّ</a></div>
@if ($of['why'])
<p class="wq-say wn"><b>{{ Verdicts::WHY[$of['why']] }}</b> @if ($of['why'] === 'none' && $reads)<a href="{{ route('law.rules.packs') }}">القواعد القانونية</a>@endif</p>
@else
<section class="sl-src lw-c"><h3>ما تغطّيه هذه القواعد</h3><p>{{ $of['coverage']->statement }}</p><p class="wq-nil">لا تغطّي: {{ $of['coverage']->outcome['lacks'] ?? '' }}، ولا دولَ الفروع: يُحكم بدولة التسجيل وحدَها.</p></section>
@if ($of['asks'])<section class="sl-next"><h3>ما ليس في الملف</h3><p>يُحسب به الجوابُ الآن، ولا يُحفظ.</p><form method="POST" action="{{ route('law.rules.ask', $e->id) }}" class="wq-invite">@csrf<input type="hidden" name="on" value="{{ $of['day'] }}">
    @foreach ($of['asks'] as $a)<label>{{ $a['label'] }}@if ($a['unit']) (<bdi>{{ $a['unit'] }}</bdi>)@endif @if ($a['type'] === 'yesno')<select class="inp" name="asked[{{ $a['key'] }}]"><option value="">لا أعرف</option>@foreach (RuleValue::YES_NO as $k => $n)<option value="{{ $k }}" @selected($a['value'] === $k)>{{ $n }}</option>@endforeach</select>@else<input class="inp" @if ($a['type'] === 'date') type="date" @elseif ($a['type'] !== 'text') inputmode="decimal" @endif name="asked[{{ $a['key'] }}]" value="{{ $a['value'] }}">@endif<small class="sub">{{ $a['wrong'] ? 'لا يُقرأ، فلم يُحسب به.' : $a['rule'] }}</small></label>@endforeach
    <button class="btn p">احسب</button></form></section>@endif
@if (! $of['verdicts'])<p class="wq-nil">لا قاعدةَ معتمدةً تسري في هذا اليوم. لا يعني هذا أن لا شيءَ يلزم.</p>@endif
@foreach ($of['verdicts'] as $x)@php $v = $x['version']; @endphp
<section class="sl-src lw-c" id="r-{{ $v->rule?->no }}"><h3>{{ $v->title }} <span class="bdg {{ $tone[$x['answer']] }}">{{ RuleWords::ANSWERS[$x['answer']] }}</span></h3>
    <p>{{ $v->statement }}</p>
    @if ($v->review_at)<p class="wq-say wn">تحتاج نظراً: {{ $v->review_why }}</p>@endif
    @if ($x['says'])<dl class="lw-d">@foreach ($x['says'] as $l => $s)<dt>{{ $l }}</dt><dd>{{ $s }}</dd>@endforeach</dl>@endif
    @if ($x['missing'])<p>ينقصنا: @foreach ($x['missing'] as $l => $why){{ $l }} ({{ $why }}){{ $loop->last ? '.' : '، ' }}@endforeach</p>@endif
    @if ($x['reasons'])<details class="wq-more"><summary>كيف حُسب؟</summary><ul class="lw-l">@foreach ($x['reasons'] as $r)<li class="lw-f"><div>{{ $r['test'] }}<small>عندنا: {{ $r['held'] }}</small></div><small>{{ ['yes' => 'نعم', 'no' => 'لا', 'unknown' => 'لا نعرف'][$r['answer']] }}@if ($r['grade'])، {{ $r['grade'] }}@endif</small></li>@endforeach</ul></details>@endif
    <p class="wq-nil">@if ($x['unverified'])بُني على ما لم يُتحقَّق منه. @endif @foreach ($x['cites'] as $c){{ $c['article'] }}، {{ $c['source']?->line() }}. @endforeach @if ($reads)<a href="{{ route('law.rules.version', $v->id) }}"><bdi>{{ $v->rule?->ref() }}</bdi> نسخة {{ $v->no }}</a>@else<bdi>{{ $v->rule?->ref() }}</bdi> نسخة {{ $v->no }}@endif</p></section>
@endforeach
<p class="wq-say">{{ RuleWords::DISCLAIMER }}</p>
@endif
@endsection
