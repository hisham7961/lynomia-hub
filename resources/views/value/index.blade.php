@extends('layouts.app')
@section('title', 'قيمة التحسينات')
@section('content')
@php
    use App\Support\Insights\Strategy\Worth\Stage;
    use App\Support\Insights\Strategy\Worth\WorthDesk;
    use App\Support\Platform\Counted;
    $sum = fn (string ...$of) => array_sum(array_intersect_key($counts, array_flip($of)));
    $n = ['attested' => $sum('attested', 'moved'), 'measured' => $sum('measured'), 'open' => $sum('unread', 'running', 'waiting')];
    $mine = count(array_filter($groups['measured'] ?? [], fn ($i) => $i['yours']));
    $was = fn (string $f, $d = null) => old('do') === 'open' ? old($f) : $d;
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">📐</span><div><h2>قيمة التحسينات</h2><p>كم ننتظر من كلِّ تحسينٍ وكم تحقّق: يُقاس قبل التنفيذ وبعده، ويصدّقه من لم يعمل فيه</p></div></div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ لها «القيمة والعمليات» بعد. يُفعَّل لكلِّ شركةٍ من مركز القدرات.' : 'لم تُفعَّل قيمةُ التحسينات لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@include('strategy._company', ['to' => 'value.index'])
@if (array_sum($n))
<section class="sl-change" aria-labelledby="im-now"><h3 id="im-now">{{ $mine ? 'ينتظر تصديقَك' : 'ما صُدِّقت قيمتُه' }}</h3>
    <p class="sl-fig">{{ $mine ?: $n['attested'] }} <small>من {{ Counted::of(array_sum($n), 'improvement') }}</small></p>
    <div class="pe-flow" role="img" aria-label="صُدِّق {{ $n['attested'] }}، وينتظر تصديقاً {{ $n['measured'] }}، ولم يُقَس {{ $n['open'] }}">@foreach (['attested' => ['h-teal', 'صُدِّق'], 'measured' => ['h-amber', 'ينتظر تصديقاً'], 'open' => ['h-graphite', 'لم يُقَس']] as $k => [$hue, $name])@if ($n[$k])<span class="{{ $hue }}" style="--n:{{ $n[$k] }}"><b>{{ $n[$k] }}</b> {{ $name }}</span>@endif @endforeach</div>
    <p class="sub">يظهر لك ما عُلِّق بسجلٍّ تقرؤه. ولا يُجمع مقياسٌ إلى مقياس، ولا متوقَّعٌ إلى متحقِّق.</p></section>
@elseif (! $groups && ! $mayWrite)@include('partials.empty', ['text' => 'لا تحسينَ يُقاس في هذه الشركة بعد.'])@endif

@foreach ($groups as $name => $rows)<section class="sl-why" aria-labelledby="im-{{ $name }}"><header><h3 id="im-{{ $name }}">{{ Stage::NAMES[$name] }}</h3><b>{{ $counts[$name] }}</b></header>
    @foreach ($rows as $i)@include('value._row', ['i' => $i])@endforeach</section>@endforeach
@if ($more)<p class="wq-nil">وبقي مما انتهى أمرُه {{ Counted::of($more, 'improvement') }} غير معروض.</p>@endif

@if ($mayWrite)
<section class="sl-next" id="add"><h3>{{ $groups ? 'تحسينٌ آخر' : 'قِس أثرَ تحسينٍ لم يبدأ' }}</h3>
@if (! $choices['records'])<p>لا فكرةَ ولا تغييرَ ولا مهمةَ تقرؤها هنا لم يبدأ تنفيذُها. خطُّ الأساس يُكتب قبل أن يبدأ.</p>
@elseif (! $choices['gauges'])<p>لا مقياسَ يقرأ حسابُك أرقامَه على الشركة كلِّها. يصلح رقمٌ ماليّ، أو مؤشرٌ يُحسب من السجلات، أو نتيجةٌ رئيسيةٌ مصدرُها سجلات.</p>
@else<p>اختر السجلَّ والمقياس. يقرأ Hub خطَّ الأساس الآن، ثم يقرأ المقياسَ نفسَه بعد التنفيذ بالأيام التي تختارها.</p>
    @if ($lessons)<details class="wq-more" open><summary>ماذا تعلّمنا من قبل</summary><ul class="wq-acted">@foreach ($lessons as $l)<li><span>{{ $l['said'] }}</span><small><a href="{{ route('value.show', $l['id']) }}">{{ $l['name'] }}</a></small></li>@endforeach</ul></details>@endif
    <form method="POST" action="{{ route('value.act') }}" class="sl-task">@csrf<input type="hidden" name="do" value="open"><input type="hidden" name="company" value="{{ $company }}">
        <label class="wide">ما الذي نحسّنه؟<input class="inp" name="name" maxlength="160" required value="{{ $was('name') }}" placeholder="تقصير الرد على التذاكر"></label>
        <label>السجلُّ الذي ينفّذه<select class="inp" name="on" required><option value="">اختر</option>@foreach ($choices['records'] as $m => $some)<optgroup label="{{ ['tasks' => 'مهام', 'changes' => 'تغييرات', 'ideas' => 'أفكار'][$m] }}">@foreach ($some as $id => $title)<option value="{{ $m }}:{{ $id }}" @selected($was('on', $on) === "{$m}:{$id}")>{{ \Illuminate\Support\Str::limit($title, 90) }}</option>@endforeach</optgroup>@endforeach</select></label>
        <label>بمَ يُقاس؟<select class="inp" name="gauge" required><option value="">اختر</option>@foreach ($choices['gauges'] as $kind => $some)<optgroup label="{{ \App\Support\Insights\Strategy\Worth\Gauge::KINDS[$kind] }}">@foreach ($some as $key => $g)<option value="{{ $key }}" @selected($was('gauge') === $key)>{{ \Illuminate\Support\Str::limit($g->name, 80) }}{{ $g->unit ? " ({$g->unit})" : '' }}{{ $g->better === 'down' ? '، نقصانُه تحسّن' : '' }}</option>@endforeach</optgroup>@endforeach</select></label>
        <label>كم نقيس بعد التنفيذ؟<select class="inp" name="days">@foreach (WorthDesk::DAYS as $d => $label)<option value="{{ $d }}" @selected((int) $was('days', 30) === $d)>{{ $label }}</option>@endforeach</select></label>
        <label>كم ننتظر أن يتحسّن؟ (بوحدة المقياس)<input class="inp mono" name="expected" inputmode="decimal" maxlength="24" value="{{ $was('expected') }}"></label>
        <label class="wide">على أيِّ أساسٍ ننتظر هذا؟<input class="inp" name="note" maxlength="600" value="{{ $was('note') }}"></label>
        @if ($choices['cut'])<p class="wq-nil wide">تُعرض أحدثُ {{ \App\Support\Insights\Strategy\Worth\WorthBook::OFFERED }} من كلِّ نوع. ولغيرها اضغط «قِس أثرَه» في صفحة السجل نفسِه.</p>@endif
        <button class="btn p">اكتب خطَّ الأساس</button></form>
@endif</section>
@endif
@endif
@endsection
