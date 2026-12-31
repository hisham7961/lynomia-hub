@extends('layouts.app')
@section('title', $v->title)
@section('content')
@php
    use App\Models\{LawRuleVersion, LawSource}; use App\Support\Law\Rules\{RuleGrammar, RuleKinds, RuleValue, RuleWords}; use App\Support\Law\Sources\SourceMarks;
    $kind = (string) $v->rule?->kind; $isCover = $kind === RuleKinds::COVERAGE; $post = route('law.rules.act'); $until = $v->until(); $today = today()->toDateString();
    $says = RuleKinds::say($kind, (array) $v->outcome); $sure = $v->state === 'active' && ! $v->isInForce($today);
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">⚖️</span><div><h2>{{ $v->title }}</h2><p>{{ $country }}، {{ RuleKinds::label($kind) }}، <bdi>{{ $v->rule?->ref() }}</bdi> نسخة {{ $v->no }}</p></div><div class="spacer"></div><a class="btn ghost" href="{{ route('law.rules.pack', $p->id) }}">قواعد {{ $country }}</a>@if ($may['write'])<a class="btn" href="{{ route('law.rules.edit', $v->id) }}">{{ $v->state === 'signed' ? 'عدّلها ويسقط توقيعُها' : 'اكتبها' }}</a>@endif</div>
<p class="wq-say {{ $v->state === 'active' && ! $v->review_at && ! $sure ? '' : 'wn' }}"><b>{{ LawRuleVersion::STATES[$v->state] }}@if ($sure){{ $v->in_force_from?->toDateString() > $today ? '، ولم يبدأ سريانُها' : '، وانتهى سريانُها' }}@endif.</b>
    @if ($v->end_reason){{ $v->end_reason }}@endif @if ($v->review_at)تحتاج نظراً: {{ $v->review_why }}@elseif ($v->state === 'draft' && $v->review_why)أُعيدت: {{ $v->review_why }}@endif</p>
@if ($v->drafted)<p class="wq-say wn">اقترح الذكاءُ أصلَها من نصّ «{{ $sources->get($v->drafted['source'] ?? '')?->title }}» كما قُرئ في <bdi>{{ $v->drafted['read_on'] ?? '' }}</bdi>. قابِلها بالنصّ قبل أن تُوقَّع.</p>@endif

<section class="sl-src lw-c"><h3>ما تقوله</h3>
    <p>{{ $v->statement ?: 'لم تُكتب بعد.' }}</p>
    <dl class="lw-d">@foreach ($says as $l => $x)<dt>{{ $l }}</dt><dd>{{ $x }}</dd>@endforeach
        <dt>تسري</dt><dd>@if ($v->in_force_from)من <bdi>{{ $v->in_force_from->toDateString() }}</bdi> {{ $until ? 'إلى ' : 'بلا نهايةٍ مكتوبة' }}<bdi>{{ $until }}</bdi>@else لم يُكتب يومُها @endif</dd></dl>
@if (! $isCover)
    <h3>متى تنطبق</h3>
    @php $ways = RuleWords::ways($v->expression, $inputs); @endphp
    @if (count($ways) > 1)<p class="wq-nil">في أيِّ حالةٍ من هذه:</p>@endif
    <ul class="lw-l">@foreach ($ways as $w)<li class="lw-f"><div>{{ $w }}</div></li>@endforeach</ul>
@endif
@if ($v->cites || ! $isCover)
    <h3>المصدر</h3>
    @if (! $v->cites)<p class="wq-nil">لا مصدرَ مكتوباً لها.</p>
    @else<ul class="lw-l">@foreach ($v->cites as $c)@php $s = $sources->get($c['source']); @endphp<li class="lw-f"><div><b>{{ $c['article'] }}</b><small>{{ $s?->line() }}</small>@if ($c['quote'] ?? null)<small>«{{ $c['quote'] }}»</small>@endif</div>@if ($s?->url)<small><a href="{{ $s->url }}" target="_blank" rel="noopener noreferrer nofollow">افتح النصّ الرسمي</a></small>@endif</li>@endforeach</ul>@endif
@endif
</section>

@if (! $isCover && $v->expression && ! isset($v->expression['always']))
<section class="sl-src lw-c" id="cases"><h3>أمثلةٌ جُرِّبت بها</h3>
    @if (! $tried)<p class="wq-nil">لا تُوقَّع قبل مثالٍ تنطبق فيه ومثالٍ لا تنطبق.</p>
    @else<ul class="lw-l">@foreach ($tried as $i => $c)<li class="lw-f"><div><b>{{ $c['name'] }}</b><small>@forelse ($c['given'] as $k => $x){{ $inputs[$k]['label'] ?? $k }}: {{ implode('، ', array_map(fn ($y) => RuleValue::say($inputs[$k]['type'] ?? 'text', $y, null, $inputs[$k]['choices'] ?? []), explode(';', $x))) }}{{ $loop->last ? '' : '. ' }}@empty كلُّها فارغة @endforelse</small></div>
        <small><span class="bdg {{ $c['got'] === $c['expect'] ? 'ok' : 'bad' }}">{{ $c['got'] === $c['expect'] ? RuleWords::ANSWERS[$c['got']] . '، كما يُنتظر' : 'أجابت «' . RuleWords::ANSWERS[$c['got']] . '» والمنتظر «' . RuleWords::ANSWERS[$c['expect']] . '»' }}</span>
        @if ($may['write'])<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="uncase"><input type="hidden" name="version" value="{{ $v->id }}"><input type="hidden" name="at" value="{{ $i }}"><button class="btn sm ghost">احذفه</button></form>@endif</small></li>@endforeach</ul>@endif
    @if ($may['write'])<details class="wq-more" @if (old('do') === 'case' || ! $tried) open @endif><summary>أضف مثالاً</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="case"><input type="hidden" name="version" value="{{ $v->id }}">
        <label class="wide">اسمُ المثال<input class="inp" name="name" maxlength="200" value="{{ old('name') }}" required></label>
        @foreach ($inputs as $k => $in)<label>{{ $in['label'] }}@if ($in['many'])، بفاصلةٍ منقوطة@endif @if ($in['type'] === 'choice' || $in['type'] === 'yesno')<select class="inp" name="given[{{ $k }}]"><option value="">غيرُ معروف</option>@foreach ($in['choices'] ?? RuleValue::YES_NO as $o => $n)<option value="{{ $o }}" @selected((old('given')[$k] ?? '') === $o)>{{ $n }}</option>@endforeach</select>@else<input class="inp" @if ($in['type'] === 'date') type="date" @endif name="given[{{ $k }}]" value="{{ old('given')[$k] ?? '' }}" placeholder="{{ $in['type'] === 'date' ? '' : 'اتركه إن كان غيرَ معروف' }}">@endif</label>@endforeach
        <label>الجوابُ المنتظر<select class="inp" name="expect" required>@foreach (['yes', 'no', 'unknown'] as $a)<option value="{{ $a }}" @selected(old('expect') === $a)>{{ RuleWords::ANSWERS[$a] }}</option>@endforeach</select></label><button class="btn">أضفه</button></form></details>@endif</section>
@endif

@if ($v->state === 'draft' || $v->state === 'signed')
<section class="sl-next lw-c" id="decide"><h3>{{ $v->state === 'draft' ? 'توقيعُ المؤهَّل' : 'اعتمادُ الشخص الثاني' }}</h3>
    @foreach ($follows as [$old, $to])<p>{{ $to === null ? "عند اعتمادها تحلّ محلَّ النسخة {$old->no}." : "عند اعتمادها تنتهي النسخةُ {$old->no} في {$to}." }}</p>@endforeach
    @php $why = $v->state === 'draft' ? $unsignable : $unapprovable; $do = $v->state === 'draft' ? 'sign' : 'approve'; @endphp
    @if ($v->state === 'draft' && $lacks)<p>ينقصها: {{ implode('، ', $lacks) }}.</p>@endif
<<<<<<< HEAD
    @if (! $isCover && $v->expression && \App\Support\Law\Rules\Simulation::reads(auth()->user()))<p><a href="{{ route('law.rules.compare', $v->id) }}">ما الذي يتغيّر على كياناتنا لو اعتُمدت؟</a></p>@endif
=======
    @if ($stopped)<p>أُوقفت متابعةُ «{{ implode('»، «', $stopped) }}»، وآخرُ ما قُرئ من صفحته لا يشبه ما نعرفه. افتحها واقرأ النصَّ كما هو الآن قبل أن تقرّر.</p>@endif
>>>>>>> merge/rules
    @if ($unread)<p>وُقّعت ولم تكن صفحةُ «{{ implode('»، «', $unread) }}» مقروءةً عندنا، فلا نعرف إن تغيّر نصُّها بعد التوقيع.</p>@endif
    @if ($marked)<p>تبدّلت هذه الأسطرُ بعد التوقيع، ولم يتغيّر غيرُها. عُلّم من قبلُ أنها تتغيّر كلَّ مرّة:</p>
    @foreach ($marked as $x)<div class="wq-say"><small>{{ $x['title'] }}</small><br>كان: {{ $x['was'] }}<br>وصار: {{ $x['now'] }}</div>@endforeach @endif
    <div class="wq-do">@if ($why === null)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="{{ $do }}"><input type="hidden" name="version" value="{{ $v->id }}"><input type="hidden" name="seen" value="{{ $seen }}">@if ($marked && $do === 'approve')<p><label><input type="checkbox" name="confirmed" value="{{ SourceMarks::confirms($marked) }}" required> قرأتُها، ولا تمسّ هذه القاعدة</label></p>@endif<button class="btn p" data-confirm="{{ $do === 'sign' ? 'توقّع أنك قابلتَ القاعدةَ بمصدرها، وأنها تقول ما يقوله.' : 'تعتمدها كما هي معروضة. يُحكم بها على كيانات هذه الدولة في الشركات المفعَّلة كلِّها.' }}">{{ $do === 'sign' ? 'راجعتُها بمصدرها، أوقّع' : 'اعتمدها' }}</button></form>@endif
        @if ($may['return'])@include('law.rules._why', ['do' => 'return', 'say' => 'أعدها إلى كاتبها', 'ask' => 'ما الذي يُصحَّح فيها؟'])@endif
        @if ($may['write'] && $v->state === 'draft')<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="discard"><input type="hidden" name="version" value="{{ $v->id }}"><button class="btn ghost" data-confirm="تُحذف المسودةُ بما فيها.">احذف المسودة</button></form>@endif</div>
    @if ($why !== null && ! ($v->state === 'draft' && $lacks))<p class="wq-nil">{{ $why }}</p>@endif</section>
@endif
@if ($may['keep'])<section class="sl-next"><h3>تحتاج نظراً</h3><p>{{ $v->review_why }}</p><p class="wq-nil">إن تغيّر حكمُها فاكتب نسخةً جديدة. وإن بقيت كما هي فقل ما الذي قابلتَه.</p><div class="wq-do">@include('law.rules._why', ['do' => 'keep', 'say' => 'بقيت كما هي', 'ask' => 'ما الذي قابلتَه؟'])</div></section>@endif
@if ($may['next'] || $may['withdraw'])<section class="sl-src lw-c"><h3>تغييرُها</h3><div class="wq-do">@if ($may['next'])<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="next"><input type="hidden" name="rule" value="{{ $v->rule_id }}"><button class="btn">اكتب نسخةً بعدها</button></form>@endif
    @if ($may['withdraw'])@include('law.rules._why', ['do' => 'withdraw', 'say' => 'اسحبها', 'ask' => 'لماذا؟ يسقط حكمُها من ساعتها.'])@endif</div></section>@endif

<section class="sl-src lw-c"><h3>من كتبها ومن اعتمدها</h3><dl class="lw-d">
    <dt>كتبها</dt><dd>{{ implode('، ', array_map(fn ($x) => $names[$x] ?? '—', (array) $v->hands)) ?: '—' }}</dd>
    <dt>وقّعها</dt><dd>@if ($v->signed_by){{ $names[$v->signed_by] ?? '—' }}، {{ $v->signed_as['title'] ?? '' }}، {{ $v->signed_as['body'] ?? '' }}، ترخيص <bdi>{{ $v->signed_as['licence_no'] ?? '' }}</bdi>، <bdi>{{ $v->signed_at?->format('Y-m-d') }}</bdi>@else لم تُوقَّع @endif</dd>
    <dt>اعتمدها</dt><dd>@if ($v->approved_by){{ $names[$v->approved_by] ?? '—' }}، <bdi>{{ $v->approved_at?->format('Y-m-d') }}</bdi>@else لم تُعتمد @endif</dd>
    @if ($v->ended_by)<dt>أنهاها</dt><dd>{{ $names[$v->ended_by] ?? '—' }}، <bdi>{{ $v->ended_at?->format('Y-m-d') }}</bdi></dd>@endif</dl>
    @if ($others->isNotEmpty())<h3>نسخُها الأخرى</h3><ul class="wq-acted">@foreach ($others as $x)<li><a href="{{ route('law.rules.version', $x->id) }}">نسخة {{ $x->no }}</a><small>{{ LawRuleVersion::STATES[$x->state] }}@if ($x->in_force_from)، من <bdi>{{ $x->in_force_from->toDateString() }}</bdi>@endif</small></li>@endforeach</ul>@endif</section>
@endsection
