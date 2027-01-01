@extends('layouts.app')
@section('title', $p['name'].' · كتابة موصل')
@section('content')
@php
    use App\Support\Connect\Build\Words;
    use App\Support\Platform\Counted;
    $isOfSets = $p['step'] === 'questions';
    $known = array_intersect_key($p['datasets'], array_flip($p['asked']));
@endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🧩</span><div><h2>{{ $p['name'] }}</h2><p>{{ $p['company'] }} · {{ $p['after'] ? 'النسخة التي تلي '.$p['after'] : 'النسخة الأولى' }} · {{ $p['came_from'] }}</p></div>
    <span class="bdg">{{ $p['said'] }}</span>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('connectbuild.index') }}">كل الموصلات</a>
</div>
@if ($p['became'])<p class="wq-say ok">سُلّمت هذه المسودة. <a href="{{ route('connectbuild.version', $p['became']) }}">افتح النسخة</a></p>@endif
@if (! $p['has_another'])<p class="wq-say wn">لا يوجد في هذه الشركة شخص آخر يعتمد هذا الموصل، فيبقى مسودة. امنح شخصاً لم يكتب فيه حق «ربط المصادر الخارجية» ليعتمده. والمالك لا يعتمد ما كتبه هو.</p>@endif

<nav class="cw-steps" aria-label="خطوات الموصل">@foreach ($p['steps'] as $key => $s)
    <a href="{{ route('connectbuild.draft', ['id' => $p['id'], 'step' => $key]) }}" @if ($key === $p['step']) aria-current="step" @endif>{{ $s['name'] }}@if ($s['faults'])<b class="bad" title="ما ينقصها">{{ $s['faults'] }}</b>@elseif ($s['is_empty'])<b>فارغة</b>@else<b class="ok" aria-label="تامة">✓</b>@endif</a>
@endforeach</nav>

@includeWhen($p['waiting'] || ! empty($p['lines']), 'connect.build._lines')

<section class="ai-form cw-form" id="step" aria-labelledby="h-step"><h3 id="h-step">{{ $p['steps'][$p['step']]['name'] }}</h3>
    <p class="tc-none">{{ $p['says'] }}</p>
    @if ($p['faults'])<ul class="sl-notes cw-faults">@foreach ($p['faults'] as $fault)<li><b>{{ $fault['place'] }}</b>: {{ $fault['says'] }}</li>@endforeach</ul>@endif
    @if ($p['may'])<form method="POST" action="{{ route('connectbuild.step', [$p['id'], $p['step']]) }}">@csrf<input type="hidden" name="lock" value="{{ $p['lock'] }}">@else<form>@endif
        <fieldset @disabled(! $p['may'])>
        @if (isset($p['fields']['']))
            @foreach ($p['fields'][''] as $f)@if ($f['as'] === 'rows')@include('connect.build._field')@endif @endforeach
            <div class="row">@foreach ($p['fields'][''] as $f)@if ($f['as'] !== 'rows')@include('connect.build._field')@endif @endforeach</div>
        @endif
        @foreach ($known as $set => $said)
            @php $its = $p['fields'][$set] ?? []; [$first, $then] = collect($its)->partition(fn ($f) => $f['is_needed'] || $f['value'] !== '' || $f['faults'] || $f['is_elsewhere'] || ! str_contains($f['at'], '.map.')); @endphp
            @if ($isOfSets || $its)
            <h4 class="cw-set">{{ $said }}@if ($isOfSets) <label><input type="checkbox" name="sets[]" value="{{ $set }}" checked> يُسأل عنها</label>@endif</h4>
            <div class="row">@foreach ($first as $f)@include('connect.build._field')@endforeach</div>
            @if ($then->isNotEmpty())<details class="wq-more"><summary>حقول أخرى ({{ $then->count() }})</summary><div class="row">@foreach ($then as $f)@include('connect.build._field')@endforeach</div></details>@endif
            @endif
        @endforeach
        @if ($isOfSets)<label>أضف نوعاً من البيانات <select class="inp" name="more"><option value="">لا شيء</option>@foreach (array_diff_key($p['datasets'], $known) as $set => $said)<option value="{{ $set }}">{{ $said }}</option>@endforeach</select></label>
        @elseif (! $known && ! isset($p['fields']['']) && $p['step'] !== 'messages')<p class="tc-none">اختر أولاً ما يُسأل عنه، في خطوة «{{ $p['steps']['questions']['name'] }}».</p>@endif
        <details class="wq-more" @if ($p['step'] === 'messages' || old('rest')) open @endif><summary>بقية الخطوة{{ $p['rest'] === '' ? '' : ' (فيها كلمات)' }}</summary>
            <p class="wq-nil">ما ليس له حقل، بصيغة JSON وبكلمات البيان نفسها.</p>
            <textarea class="inp" name="rest" rows="{{ min(16, 4 + substr_count($p['rest'], "\n")) }}" dir="ltr" spellcheck="false" aria-label="بقية الخطوة">{{ old('rest', $p['rest']) }}</textarea></details>
        @if ($p['may'])<button class="btn p">احفظ الخطوة</button>@endif
        </fieldset>
    </form>
</section>

@if ($p['may'])
<section class="ai-form" id="hand-in" aria-labelledby="h-hand"><h3 id="h-hand">سلّمها للاعتماد</h3>
    @if ($p['one_waits'])<p class="tc-none">توجد نسخة من هذا الموصل تنتظر الاعتماد. <a href="{{ route('connectbuild.version', $p['one_waits']) }}">افتحها</a>، فلا تُسلَّم أخرى قبل القرار.</p>
    @elseif ($p['faults_all'])<p class="tc-none">بقي {{ Counted::of($p['faults_all'], 'matter') }} قبل التسليم، والعدد عند كل خطوة.</p>
    @elseif ($p['waiting'])<p class="tc-none">بعض ما اقتُرح ما زال ينتظر قرارك.</p>
    @elseif (! $p['has_another'])<p class="tc-none">تبقى مسودة حتى يوجد من يعتمدها.</p>
    @else
    <form method="POST" action="{{ route('connectbuild.hand_in', $p['id']) }}">@csrf<input type="hidden" name="lock" value="{{ $p['lock'] }}">
        <label>لماذا <input class="inp" name="because" value="{{ old('because') }}" required maxlength="300" placeholder="ما الجديد فيها، لمن سيعتمدها"></label>
        <p class="tc-none">بعد التسليم لا يتغيّر فيها حرف. كتب فيها: {{ implode('، ', $p['authors']) }}، ولا يعتمدها أحد منهم.</p>
        <button class="btn p">سلّم النسخة</button></form>
    @endif
    <form method="POST" action="{{ route('connectbuild.drop', $p['id']) }}" data-confirm="يضيع ما كُتب فيها">@csrf<button class="btn ghost sm">اترك المسودة</button></form>
</section>
@endif
@endsection
