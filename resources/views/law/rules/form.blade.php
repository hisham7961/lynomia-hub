@extends('layouts.app')
@section('title', $v->title)
@section('content')
@php
    use App\Support\Law\Rules\{RuleForm, RuleGrammar, RuleInputs, RuleKinds, RuleValue};
    $isCover = $kind === RuleKinds::COVERAGE; $back = route('law.rules.version', $v->id);
    $when = array_slice([...(array) old('when', $rows ?? []), ...array_fill(0, RuleForm::ROWS, [])], 0, min(RuleForm::ROWS, max(2, count((array) old('when', $rows ?? [])) + 2)));
    $cites = array_slice([...(array) old('cites', $v->cites ?? []), [], []], 0, max(2, count((array) old('cites', $v->cites ?? [])) + 1));
    $asked = old('asked') ?? collect((array) $v->inputs)->mapWithKeys(fn ($x, $k) => [substr($k, strlen(RuleInputs::ASKED)) => $x])->all();
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">⚖️</span><div><h2>{{ $v->title }}</h2><p><bdi>{{ $v->rule?->ref() }}</bdi> نسخة {{ $v->no }}، {{ RuleKinds::label($kind) }}</p></div><div class="spacer"></div><a class="btn ghost" href="{{ $back }}">عُد إلى القاعدة</a></div>
@if ($rows === null)<p class="wq-say wn">شرطُ هذه القاعدة لا يعرضه النموذج، فلا يُعدَّل منه.</p>@else
<form method="POST" action="{{ route('law.rules.act') }}" class="sl-next">@csrf<input type="hidden" name="do" value="write"><input type="hidden" name="version" value="{{ $v->id }}">
    @if ($v->state === 'signed')<p class="wq-say wn">وقّعها مؤهَّل. إن حفظتَ تعديلاً سقط توقيعُه.</p>@endif
    <div class="sl-task">
        <label class="wide">اسمُها<input class="inp" name="title" id="f-title" maxlength="200" value="{{ old('title', $v->title) }}" required></label>
        <label class="wide">{{ $isCover ? 'ما الذي تغطّيه قواعدُ هذه الدولة؟' : 'القاعدةُ بكلامٍ يُقرأ' }}<textarea class="inp" name="statement" id="f-statement" rows="4" maxlength="5000" required>{{ old('statement', $v->statement) }}</textarea></label>
        @foreach (RuleKinds::KINDS[$kind]['fields'] as $f => [$type, $label, $must])<label class="{{ $type === 'text' ? 'wide' : '' }}">{{ $label }}<input class="inp {{ $type === 'text' ? '' : 'mono' }}" name="outcome[{{ $f }}]" id="f-outcome.{{ $f }}" value="{{ old("outcome.$f", $v->outcome[$f] ?? '') }}" @required($must) @if ($type === 'currency') dir="ltr" placeholder="KWD" maxlength="12" @elseif ($type !== 'text') inputmode="decimal" @endif></label>@endforeach
        <label>تسري من<input class="inp mono" type="date" name="from" id="f-from" value="{{ old('from', $v->in_force_from?->toDateString()) }}"></label>
        <label>إلى، إن كانت لها نهاية<input class="inp mono" type="date" name="to" id="f-to" value="{{ old('to', $v->in_force_to?->toDateString()) }}"></label>
    </div>
@if (! $isCover)
    <h3 class="lw-h" id="f-when">متى تنطبق؟</h3>
        <label class="cb-in"><input type="checkbox" name="always" value="1" @checked(old('_token') ? old('always') : isset($v->expression['always']))> على كلِّ كيانٍ مسجَّلٍ في هذه الدولة، بلا شرط</label>
        <p class="wq-nil">أسطرُ الحالة الواحدة تتحقّق كلُّها معاً. وإن كان لها أكثرُ من حالة فأعطِ كلَّ حالةٍ رقماً. وأكثرُ من قيمةٍ تُفصل بفاصلةٍ منقوطة.</p>
        @foreach ($when as $i => $x)<div class="sl-task lw-src">
            <label>الحالة<input class="inp mono" type="number" min="1" max="12" name="when[{{ $i }}][group]" value="{{ $x['group'] ?? 1 }}"></label>
            <label>ما الذي يُنظر فيه؟<select class="inp" data-cf name="when[{{ $i }}][input]"><option value="">سطرٌ فارغ</option><optgroup label="من الملف">@foreach ($inputs as $k => $in)<option value="{{ $k }}" @selected(($x['input'] ?? '') === $k)>{{ $in['label'] }}</option>@endforeach</optgroup><optgroup label="يُسأل عنه ساعةَ التقييم">@foreach (range(1, RuleInputs::MAX_ASKED) as $n)<option value="{{ RuleInputs::ASKED . $n }}" @selected(($x['input'] ?? '') === RuleInputs::ASKED . $n)>السؤال {{ $n }}@if ($asked[$n]['label'] ?? null): {{ $asked[$n]['label'] }}@endif</option>@endforeach</optgroup></select></label>
            <label>إن كان قائمة<select class="inp" name="when[{{ $i }}][of]">@foreach (['any', 'all'] as $k)<option value="{{ $k }}" @selected(($x['of'] ?? '') === $k)>{{ RuleGrammar::OF[$k] }}</option>@endforeach</select></label>
            <label>المقارنة<select class="inp" name="when[{{ $i }}][op]">@foreach (RuleGrammar::OPS as $k => $l)<option value="{{ $k }}" @selected(($x['op'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>القيمة<input class="inp" name="when[{{ $i }}][value]" value="{{ $x['value'] ?? '' }}"></label>
            <label>العملة، للمبلغ<input class="inp" dir="ltr" maxlength="12" name="when[{{ $i }}][unit]" value="{{ $x['unit'] ?? '' }}"></label></div>@endforeach
    <details class="wq-more" @if ($asked) open @endif><summary>أضف سؤالاً عمّا ليس في الملف</summary><p class="wq-nil">مثل مبيعات السنة. يُكتب جوابُه حين تُقرأ القواعدُ على كيان، ولا يُحفظ.</p>
        @foreach (range(1, RuleInputs::MAX_ASKED) as $n)<div class="sl-task lw-src"><label>السؤال {{ $n }}<input class="inp" name="asked[{{ $n }}][label]" maxlength="200" value="{{ $asked[$n]['label'] ?? '' }}"></label>
            <label>نوعُ جوابه<select class="inp" name="asked[{{ $n }}][type]">@foreach (array_diff_key(RuleValue::TYPES, ['choice' => 1, 'currency' => 1]) as $k => $l)<option value="{{ $k }}" @selected(($asked[$n]['type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>العملة، للمبلغ<input class="inp" dir="ltr" maxlength="12" name="asked[{{ $n }}][unit]" value="{{ $asked[$n]['unit'] ?? '' }}"></label></div>@endforeach</details>
@endif
    <h3 class="lw-h" id="f-cites">المصدر</h3>
        @if ($sources->isEmpty())<p class="wq-nil">لا مصدرَ مسجَّلاً لهذه الدولة. <a href="{{ route('law.rules.pack', $v->rule?->pack_id) }}#sources">سجّل النصَّ الرسميَّ أولاً</a>.</p>
        @else @foreach ($cites as $i => $x)<div class="sl-task lw-src"><label>النصّ<select class="inp" name="cites[{{ $i }}][source]"><option value="">لا شيء</option>@foreach ($sources as $s)<option value="{{ $s->id }}" @selected(($x['source'] ?? '') === $s->id)>{{ \Illuminate\Support\Str::limit($s->line(), 90) }}</option>@endforeach</select></label>
            <label>المادةُ أو البند<input class="inp" name="cites[{{ $i }}][article]" maxlength="120" value="{{ $x['article'] ?? '' }}"></label>
            <label class="wide">نصُّها كما هو<textarea class="inp" name="cites[{{ $i }}][quote]" rows="2" maxlength="2000">{{ $x['quote'] ?? '' }}</textarea></label></div>@endforeach @endif
    <p><button class="btn p">احفظ المسودة</button></p>
</form>@endif
@endsection
