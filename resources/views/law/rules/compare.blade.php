@extends('layouts.app')
@section('title', 'أثر: ' . $v->title)
@section('content')
@php use App\Support\Law\Rules\{RuleWords, Simulation}; $said = fn (string $a, array $s) => (RuleWords::ANSWERS[$a] ?? 'لا قاعدةَ سارية') . ($s ? ': ' . implode('، ', array_map(fn ($k, $x) => "$k $x", array_keys($s), $s)) : ''); $tone = ['changed' => 'wn', 'same' => 'ok']; @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">⚖️</span><div><h2>لو اعتُمدت: {{ $v->title }}</h2><p>{{ $country }}، <bdi>{{ $v->rule?->ref() }}</bdi> نسخة {{ $v->no }}، بما في ملفّات الكيانات يوم <bdi>{{ $of['day'] }}</bdi>.</p></div><div class="spacer"></div><a class="btn ghost" href="{{ route('law.rules.version', $v->id) }}">القاعدة</a></div>
<p class="wq-say wn">{{ Simulation::NOT_A_VERDICT }}</p>
@if ($of['why'])<p class="wq-nil">{{ $of['why'] }}</p>
@else
<p class="wq-nil">{{ $of['now'] ? 'تُقابَل بالنسخة ' . $of['now']->no . ' السارية ذلك اليوم.' : 'لا نسخةَ ساريةً لهذه القاعدة ذلك اليوم.' }} @if (! $of['covered'])ولا بيانَ تغطيةٍ معتمداً لهذه الدولة: لا نعرف ما يلزم فيها اليوم، ولا يُحكم بهذه القاعدة قبل اعتماده.@endif</p>
@if (! $of['rows'])<p class="wq-nil">لا كيانَ في هذه الدولة يظهر لك ممّا فُعِّلت له.</p>
@else<section class="sl-src lw-c"><h3>كياناتنا</h3><ul class="lw-l">@foreach ($of['rows'] as $x)<li class="lw-f"><div><b><a href="{{ route('law.entity', $x['id']) }}">{{ $x['entity'] }}</a></b>
    @if ($x['change'] !== 'hidden')<small>اليوم: {{ $said($x['before'], $x['was']) }}</small><small>بعدها: {{ $said($x['after'], $x['says']) }}</small>@endif
    @if ($x['missing'])<small>ينقصنا: {{ implode('، ', array_map(fn ($k, $w) => "$k ($w)", array_keys($x['missing']), $x['missing'])) }}</small>@endif
    @if ($x['unverified'] && $x['change'] !== 'hidden')<small>بُني على ما لم يُتحقَّق منه.</small>@endif</div>
    <small><span class="bdg {{ $tone[$x['change']] ?? '' }}">{{ Simulation::CHANGES[$x['change']] }}</span></small></li>@endforeach</ul></section>@endif
@if ($of['more'])<p class="wq-say wn">حُسب لأوّل {{ Simulation::MOST }} كيانٍ يظهر لك، وبقي غيرُها.</p>@endif
@endif
@endsection
