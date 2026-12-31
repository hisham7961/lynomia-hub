@extends('layouts.app')
@section('title', $i['name'])
@section('content')
@php
    $post = route('value.act'); $v = $i['values']; $see = $i['numbers']; $stage = $i['stage'];
    $now = fn (string $kind) => $v[$kind] && $v[$kind][0]['current'] ? $v[$kind][0] : null;
    [$expected, $measured, $attested] = [$now('expected'), $now('measured'), $now('attested')];
    $was = fn (string $do) => fn (string $f, $d = null) => old('do') === $do ? old($f) : $d;
    $big = match (true) { ! $see => $i['stage_label'], $attested !== null => $attested['said'], $measured !== null => $measured['said'], $stage === 'running' => 'لم تنتهِ أيامُه', $stage === 'waiting' => 'لم يُنفَّذ بعد', default => 'لم يُقَس' };
    $small = match (true) { ! $see => '', $stage === 'measured' && $attested !== null => 'صُدِّق على قراءةٍ سابقة، وقيس من جديد', $attested !== null => ['won' => 'تحسّنٌ صُدِّق', 'nothing' => 'لا أثرَ له', 'lost' => 'خسارةٌ صُدِّقت'][$attested['outcome']], $measured !== null => 'قيس، ولم يُصدَّق بعد', $stage === 'running' => "يُقاس بعد {$i['to']}", default => '' };
    // قصةُ التحسين بأيامها، الأحدثُ أولاً
    $story = [];
    if ($i['base']) $story[] = [$i['base']['to'], 'خطُّ الأساس: ' . $i['base']['said'], ($i['base']['from'] ? "مجموعُ الأيام من {$i['base']['from']} إلى {$i['base']['to']}." : 'قيمتُه يومَها.') . " قرأه Hub، وعلّقه {$i['by']} في {$i['on']}."];
    if ($i['done_on']) $story[] = [$i['done_on'], 'نُفِّذ', ''];
    if ($i['to']) $story[] = [$i['to'], $stage === 'running' ? 'تنتهي أيامُ قياسه' : 'انتهت أيامُ قياسه', "بدأت في {$i['from']}."];
    foreach (array_reverse($v['measured']) as $m) $story[] = [$m['on'], 'قيس: ' . $m['said'], "من {$m['before']} إلى {$m['after']}." . ($m['current'] ? '' : ' قُرئ بعده من جديد.')];
    foreach (array_reverse($v['attested']) as $a) $story[] = [$a['on'], 'صُدِّق: ' . $a['said'], "صدّقه {$a['by']}." . ($a['current'] ? '' : ' صُدِّق بعده من جديد.')];
    $story = collect($story)->groupBy(0)->sortKeysDesc();
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">📐</span><div><h2>{{ $i['name'] }}</h2><p>{{ $i['kind'] }}@if ($i['record'] && $i['record_url']) <a href="{{ $i['record_url'] }}">{{ $i['record'] }}</a>@elseif ($i['record']) «{{ $i['record'] }}»@endif</p></div><div class="spacer"></div>
    <a class="btn" href="{{ route('value.index', ['company' => $i['company_id']]) }}">كل التحسينات</a></div>
@error('measure')<p class="wq-say bad">{{ $message }}</p>@enderror
@if (! $see)<p class="wq-say wn">المقياسُ الذي يُقاس به هذا التحسين لا يظهر لحسابك، فلا تظهر أرقامُه هنا.</p>@endif

<section class="sl-change" aria-labelledby="im-is"><h3 id="im-is">{{ $i['stage_label'] }}</h3>
    <p class="sl-fig">{{ $big }} @if ($small)<small>{{ $small }}</small>@endif</p>
    <p class="sub">{{ $i['said'] }}@if ($i['blocked']) {{ $i['blocked'] }}.@endif @if ($i['gauge'])المقياس: {{ $i['gauge'] }}.@endif</p>
    @if ($see)<dl class="sl-counts">
        <div><dt>قبل التنفيذ @if ($measured)<small>@if ($measured['was_from'])<bdi>{{ $measured['was_from'] }}</bdi> إلى @endif<bdi>{{ $measured['was_to'] }}</bdi></small>@endif</dt><dd>{{ $measured['before'] ?? $i['base']['said'] }}</dd></div>
        <div><dt>بعده @if ($measured)<small>@if ($measured['was_from'])<bdi>{{ $measured['from'] }}</bdi> إلى <bdi>{{ $measured['to'] }}</bdi>@else<bdi>{{ $measured['on'] }}</bdi>@endif</small>@endif</dt><dd>{{ $measured['after'] ?? 'غير معلوم' }}</dd></div>
        <div><dt>المتوقَّع @if ($expected && $expected['note'])<small>{{ $expected['note'] }}</small>@endif</dt><dd>{{ $expected['said'] ?? 'لم يُكتب' }}</dd></div>
        <div><dt>المتحقِّق @if ($attested)<small>{{ $attested['net'] ? 'بعد كلفته: ' . $attested['net'] : ($attested['cost'] ? 'بلا طرح كلفته' : 'كلفتُه غيرُ معلومة') }}</small>@endif</dt><dd>{{ $attested['said'] ?? 'غير معلوم' }}</dd></div>
        @if ($attested && $attested['cost'])<div><dt>كلفتُه</dt><dd>{{ $attested['cost'] }}</dd></div>@endif
    </dl>@endif
    @if ($measured && $measured['moved_to'])<p class="wq-say wn">يقول المصدرُ منذ <bdi>{{ $measured['moved_on'] }}</bdi>: {{ $measured['moved_to'] }}. كان يومَ القياس: {{ $measured['said'] }}.</p>@endif
    @if ($measured && $measured['notes'])<ul class="sl-notes">@foreach ($measured['notes'] as $x)<li>{{ $x }}</li>@endforeach</ul>@endif
</section>

@if ($i['near'] || $i['meanwhile'] || $attested)<section class="sl-src" aria-labelledby="im-else"><h3 id="im-else">ما حدث غيرُه في هذه الأيام</h3><p class="sub">تحرّكُ الرقم مع التنفيذ ليس دليلاً على أنه سببُه.</p>
    @if ($attested)<p>{{ $attested['beside'] }} <small class="sub">كتبه {{ $attested['by'] }} مع التصديق.</small></p>@if ($attested['note'])<p>{{ $attested['note'] }}</p>@endif @endif
    @if ($i['near'] || $i['meanwhile'])<ul class="wq-acted">
        @foreach ($i['near'] as $o)<li><span>@if ($o['id'])<a href="{{ route('value.show', $o['id']) }}">{{ $o['name'] }}</a>@else تحسينٌ لا يظهر لحسابك @endif</span><small>يُقاس بالمقياس نفسِه من <bdi>{{ $o['from'] }}</bdi> إلى <bdi>{{ $o['to'] }}</bdi>: قد يُنسب التغيُّرُ الواحد إلى الاثنين.</small></li>@endforeach
        @foreach ($i['meanwhile'] as $c)<li><span><a href="{{ $c['url'] }}">{{ $c['name'] }}</a></span><small>تغييرٌ نُفِّذ في <bdi>{{ $c['on'] }}</bdi></small></li>@endforeach</ul>@if ($i['meanwhile_more'])<p class="wq-nil">ونُفِّذ في هذه الأيام غيرُها: {{ \App\Support\Platform\Counted::of($i['meanwhile_more'], 'record') }}.</p>@endif @endif</section>@endif

@if ($stage === 'measured' && $i['bar'] === null)<section class="sl-next" id="attest"><h3>صدّق ما تحقّق</h3>@php $a = $was('attest'); @endphp
    <p>كم من هذا التغيُّر يعود إلى التحسين؟ لا يُصدَّق أكثرُ مما قيس، ويُكتب التصديقُ باسمك.@if (! $confirmed) يطلب تأكيدَ هويتك: <a href="{{ route('stepup.show', ['next' => route('value.show', $i['id'], false)]) }}">أكّدها أولاً</a> حتى لا تعيد الكتابة.@endif</p>
    <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="attest"><input type="hidden" name="improvement" value="{{ $i['id'] }}"><input type="hidden" name="seen" value="{{ $i['seen'] }}">
        <label>القيمة{{ $i['unit'] ? " ({$i['unit']})" : '' }}، والسالبُ لما ساء<input class="inp mono" name="amount" inputmode="text" maxlength="24" required value="{{ $a('amount', $i['most']) }}"></label>
        <label>كلفتُه إن عُرفت<input class="inp mono" name="cost" inputmode="decimal" maxlength="20" value="{{ $a('cost') }}"></label>
        <label>عملةُ الكلفة<select class="inp" name="cost_currency"><option value="">اختر</option>@foreach (\App\Support\Insights\Strategy\Market\RivalDesk::CURRENCIES as $c)<option value="{{ $c }}" @selected($a('cost_currency') === $c)>{{ \App\Support\Money\CurrencyCode::label($c) }}</option>@endforeach</select></label>
        <label class="wide">ما الذي حدث غيرُه في هذه الأيام؟<textarea class="inp" name="beside" rows="2" maxlength="2000" required placeholder="عرضُ نهاية الشهر، أو: لا نعرف شيئاً غيرَه">{{ $a('beside') }}</textarea></label>
        <label class="wide">إن صدّقتَ أقلَّ مما قيس، فلماذا؟<input class="inp" name="note" maxlength="600" value="{{ $a('note') }}"></label>
        <button class="btn p">صدّق القيمة</button></form></section>
@elseif ($stage === 'measured')<section class="sl-next"><h3>ينتظر من يصدّقه</h3><p>{{ $i['bar'] }}.</p></section>@endif

@if ($i['lesson'] || ($i['may_learn'] && $mayWrite))<section class="sl-src" aria-labelledby="im-learn"><h3 id="im-learn">ماذا تعلّمنا؟</h3>
    @if ($i['lesson'])<p>{{ $i['lesson']['said'] }} <small class="sub">كتبه {{ $i['lesson']['by'] }} في <bdi>{{ $i['lesson']['on'] }}</bdi>.</small></p>@endif
    @if ($i['may_learn'] && $mayWrite)<details class="wq-more" @if (! $i['lesson'] || old('do') === 'learn') open @endif><summary>{{ $i['lesson'] ? 'غيّره' : 'اكتبه لمن يأتي بعدك' }}</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="learn"><input type="hidden" name="improvement" value="{{ $i['id'] }}">
        <label class="wide">ما الذي نكرّره، وما الذي لا نكرّره؟<textarea class="inp" name="lesson" rows="2" maxlength="600" required>{{ $was('learn')('lesson', $i['lesson']['said'] ?? '') }}</textarea></label>@error('lesson')<p class="wq-say bad">{{ $message }}</p>@enderror<button class="btn">احفظ</button></form></details>@endif</section>@endif

<section class="sl-src" aria-labelledby="im-days"><h3 id="im-days">أيامُه</h3>
    <div class="wq-log">@foreach ($story as $on => $that)<div><time class="mono" datetime="{{ $on }}">{{ $on }}</time><ol>@foreach ($that->reverse() as [, $what, $more])<li><b>{{ $what }}</b>@if ($more)<small>{{ $more }}</small>@endif</li>@endforeach</ol></div>@endforeach</div>
    @if ($mayWrite && in_array($stage, ['unread', 'measured', 'moved', 'attested'], true))<div class="wq-do"><form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="measure"><input type="hidden" name="improvement" value="{{ $i['id'] }}"><button class="btn">{{ $measured ? 'اقرأ المقياسَ من جديد' : 'اقرأ المقياسَ الآن' }}</button></form>
        @if ($stage === 'unread' && $mayTask)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="task"><input type="hidden" name="improvement" value="{{ $i['id'] }}"><button class="btn">افتح مهمةً لقياسه</button></form>@endif</div>@endif
</section>

@if ($mayWrite && ! in_array($stage, ['measured', 'moved', 'attested', 'dropped'], true))<section class="sl-src"><h3>عدّله أو اتركه</h3>
    @if ($see && $stage === 'waiting' && ! $i['begun'])<details class="wq-more" @if (old('do') === 'expect') open @endif><summary>{{ $expected ? 'غيّر ما ننتظره' : 'اكتب ما ننتظره' }}</summary>@php $e = $was('expect'); @endphp
        <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="expect"><input type="hidden" name="improvement" value="{{ $i['id'] }}">
            <label>كم ننتظر أن يتحسّن؟{{ $i['unit'] ? " ({$i['unit']})" : '' }}<input class="inp mono" name="expected" inputmode="decimal" maxlength="24" required value="{{ $e('expected') }}"></label>
            <label class="wide">على أيِّ أساس؟<input class="inp" name="note" maxlength="600" required value="{{ $e('note', $expected['note'] ?? '') }}"></label><button class="btn p">احفظ</button></form></details>@endif
    <details class="wq-more" @if (old('do') === 'drop') open @endif><summary>اتركه</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="drop"><input type="hidden" name="improvement" value="{{ $i['id'] }}">
        <label class="wide">لماذا نتركه؟<input class="inp" name="why" maxlength="300" required value="{{ $was('drop')('why') }}"></label><button class="btn">اترك التحسين</button></form></details></section>@endif
@endsection
