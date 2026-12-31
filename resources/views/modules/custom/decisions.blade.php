{{-- قضيةُ القرار: ما الخيارات، وما الدليل، وماذا نتوقع، وماذا حدث. يتوقع $row (القرار) --}}
@php
    use App\Support\Finance\Currency;
    use App\Support\Insights\Decisions\{Criteria, DecisionCase, Evidence, Weights};
    use App\Support\Platform\Modules\FieldMask;
    $dc = DecisionCase::page(auth()->user(), $row);
@endphp
@if ($dc)
@php
    [$rd, $w, $by, $ev] = [$dc['round'], $dc['weighing'], $dc['by'], $dc['evidence']];
    $draft = ! $rd || $rd->state === 'draft';
    $write = $dc['mayWrite'] && $draft;
    $post = route('decisions.case', $row->id);
    $hid = fn ($t) => $dc['words'] ? $t : (filled($t) ? '•••' : null);
    $num = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 3), '0'), '.');
    $unit = (string) ($rd?->measure_unit ?? '');
    $say = fn ($v) => $v === null ? '—' : trim($num($v) . ' ' . $unit);
    $day = fn ($d) => $d?->translatedFormat('j F Y');
    $chosen = $rd?->chosen_option_id;
    $states = ['draft' => 'قيد الدراسة', 'agreed' => 'نافذ', 'judged' => 'سُجّلت نتيجته', 'replaced' => 'حلّت محلها جولة أحدث'];
    $due = $rd?->state === 'agreed' && $rd->review_on->lte(today());
    $execName = $row->exec_id && hub_field_mode(auth()->user(), 'decisions', 'execId') !== 'hide' ? $row->exec?->name : null;
@endphp
<section class="wq-case" id="case">
<header class="wq-h"><h3>قضية القرار</h3><p><b class="{{ $due ? 'soon' : '' }}">{{ $states[$rd?->state ?? 'draft'] }}</b>@if (($rd?->round ?? 1) > 1)<b>الجولة {{ $rd->round }}</b>@endif</p></header>

@if ($draft)
    @if ($dc['lacks'])
        <div class="wq-say"><b>قبل الاعتماد:</b> {{ implode(' ', $dc['lacks']) }}@if (blank($row->exec_id) && hub_can(auth()->user(), 'decisions', 'e')) <a href="{{ route('m.edit', ['decisions', $row->id]) }}">حدد المسؤول</a>@endif</div>
    @else
        <div class="wq-next"><p>اكتملت القضية. بعد الاعتماد لا يتغير النص ولا الخيارات ولا المتوقع إلا بجولة جديدة.</p>
            @if ($dc['mayAgree'])<div><form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="agree"><button class="btn p" data-confirm="اعتماد القرار؟ بعده لا يُعدَّل إلا بجولة جديدة.">اعتمد القرار</button></form></div>
            @else<div>يعتمده صاحب القرار</div>@endif</div>
    @endif
@elseif ($due)
    <div class="wq-next"><p>حان يوم المراجعة ({{ $day($rd->review_on) }}). ماذا حدث فعلاً؟</p></div>
@endif

@if ($w)
<div class="wq-opts tblwrap"><table>
    <caption>{{ $w['says'] }}@if ($w['best']) <span>الثقة: {{ ['high' => 'عالية', 'medium' => 'متوسطة', 'low' => 'منخفضة'][$w['sure']] }}. {{ implode(' ', $w['because']) }}</span>@endif</caption>
    <thead><tr><th scope="col">المعيار</th>
    @foreach ($dc['options'] as $o)@php $r = $w['rows'][$o->id]; @endphp
        <th scope="col" class="{{ $o->id === $chosen ? 'pick' : '' }}">
            @if ($o->id === $chosen)<em>المختار</em>@elseif ($o->id === $w['best'])<em class="lead">المتقدم</em>@endif
            <strong>{{ $o->name }}</strong>
            <b class="mono">{{ $r['score'] ?? '؟' }}</b>
            <small>@if ($r['blockers']) ممنوع: {{ implode('، ', $r['blockers']) }}
                @elseif ($r['score'] === null) المعروف عنه {{ $num($r['coverage']) }}٪، والأقل {{ $num($by['least']) }}٪
                @elseif ($r['low'] !== $r['high']) بين {{ $num($r['low']) }} و{{ $num($r['high']) }} متى عُرف الباقي
                @else كل معاييره معروفة @endif</small>
        </th>@endforeach</tr></thead>
    <tbody>@foreach (Criteria::LABELS as $key => $label)
        <tr><th scope="row">{{ $label }}<small>{{ $num($by['weights'][$key] ?? 0) }}٪</small></th>
        @foreach ($dc['options'] as $o)@php $m = $w['rows'][$o->id]['marks'][$key]; @endphp
            <td class="{{ $o->id === $chosen ? 'pick' : '' }} {{ $m['blocks'] ? 'stop' : '' }}">
                <i class="{{ $m['value'] === null ? 'unk' : ((float) $m['value'] < 50 ? 'lo' : 'up') }}" style="--a:{{ min(50, (float) ($m['value'] ?? 50)) }}%;--b:{{ abs(50 - (float) ($m['value'] ?? 50)) }}%" aria-hidden="true"></i>
                <small>{{ $m['why'] }}@if ($key === 'money' && $o->gain !== null) <span class="mono">{{ Currency::format($o->gain, $rd->currency) }}</span>@elseif ($key === 'cash' && $o->cash_need !== null) <span class="mono">{{ Currency::format($o->cash_need, $rd->currency) }}</span>@elseif ($key === 'risk' && filled($o->risk)) <span>{{ $hid($o->risk) }}</span>@endif</small></td>@endforeach</tr>@endforeach
        <tr class="ev"><th scope="row">الدليل</th>@foreach ($dc['options'] as $o)@php $s = $ev['strength'][$o->id] ?? null; @endphp
            <td class="{{ $o->id === $chosen ? 'pick' : '' }}">@if ($o->is_nothing)<small>عليه تُقاس البقية</small>@else<b>{{ Evidence::LEVELS[$s['level'] ?? 'unknown'] }}</b><small>{{ $s['because'] ?? 'قول بلا دليل.' }}</small>@endif</td>@endforeach</tr>
    </tbody></table></div>
    <p class="wq-nil">الخط في المنتصف هو ترك الأمور كما هي. الأرصدة قواعد على ما كتبتموه، والنقد المتوفر فيها {{ $rd->cash_available === null ? 'غير مكتوب' : Currency::format($rd->cash_available, $rd->currency) . ' ' . $rd->currency }}، والمبالغ بعملة {{ $rd->currency }}.</p>
    @if ($chosen && filled($rd->chosen_why))<p class="wq-say ok"><b>لماذا «{{ $w['rows'][$chosen]['name'] ?? '' }}»:</b> {{ $hid($rd->chosen_why) }}</p>@endif
@else
    <p class="wq-nil">لم تُكتب خيارات بعد. ابدأ بالخيار الذي تميلون إليه، ويُضاف «{{ DecisionCase::NOTHING }}» تلقائياً ليُقاس عليه.</p>
@endif

@if ($write)
<div class="wq-do">
    <details class="wq-more" @if (! $rd) open @endif><summary>أضف خياراً</summary>@include('partials.decision_option', ['o' => null])</details>
    @foreach ($dc['options']->reject->is_nothing as $o)<details class="wq-more"><summary>عدّل «{{ \Illuminate\Support\Str::limit($o->name, 24) }}»</summary>@include('partials.decision_option', ['o' => $o])</details>@endforeach
    @if ($dc['options']->count() > 1)<details class="wq-more" @if (! $dc['lacks'] || $chosen) @else open @endif><summary>{{ $chosen ? 'غيّر الاختيار' : 'اختر' }}</summary>
        <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="choose">
            <label>الخيار<select class="inp" name="option" required><option value="">اختر</option>@foreach ($dc['options'] as $o)<option value="{{ $o->id }}" @selected(old('option', $chosen) === $o->id)>{{ $o->name }}</option>@endforeach</select></label>
            <label>لماذا هذا دون غيره؟<textarea class="inp" name="why" rows="2" maxlength="2000" required>{{ old('do') === 'choose' ? old('why') : $rd->chosen_why }}</textarea></label>
            <button class="btn p">سجّل الاختيار</button></form></details>@endif
</div>
@endif

<div class="wq-ws">
<section class="wq-box"><h4>المتوقع والنتيجة @if ($rd?->review_on)<small>المراجعة {{ $day($rd->review_on) }}</small>@endif</h4>
    @if ($rd && $rd->expected_value !== null)
        @php
            $exp = (float) $rd->expected_value; $span = abs($exp) * (float) $rd->tolerance / 100;
            $pts = array_filter([$exp - $span, $exp + $span, $rd->before_value === null ? null : (float) $rd->before_value, $rd->actual_value === null ? null : (float) $rd->actual_value], fn ($v) => $v !== null);
            [$lo, $hi] = [min($pts), max($pts)]; $pad = max(($hi - $lo) * .08, .001); $at = fn ($v) => round(((float) $v - $lo + $pad) / ($hi - $lo + 2 * $pad) * 100, 2);
        @endphp
        <p><strong>{{ $hid($rd->measure) }}</strong> <small>{{ $rd->higher_is_better ? 'الأعلى أفضل' : 'الأقل أفضل' }}، والهامش {{ $num($rd->tolerance) }}٪</small></p>
        <div class="wq-aimline" aria-hidden="true"><i class="band" style="--a:{{ $at($exp - $span) }}%;--b:{{ $at($exp + $span) - $at($exp - $span) }}%"></i>
            @if ($rd->before_value !== null)<i class="was" style="--a:{{ $at($rd->before_value) }}%"></i>@endif<i class="exp" style="--a:{{ $at($exp) }}%"></i>
            @if ($rd->actual_value !== null)<i class="now {{ $rd->outcome }}" style="--a:{{ $at($rd->actual_value) }}%"></i>@endif</div>
        <dl class="wq-facts"><div><dt>قبل القرار</dt><dd class="mono">{{ $say($rd->before_value) }}</dd></div><div><dt>المتوقع</dt><dd class="mono">{{ $say($rd->expected_value) }}</dd></div>
            <div><dt>ما حدث</dt><dd class="mono">{{ $rd->actual_value === null ? 'لم يُسجَّل' : $say($rd->actual_value) }}</dd></div></dl>
        @if ($dc['judged'])<p class="wq-say {{ $rd->outcome === 'worse' ? 'bad' : 'ok' }}"><b>{{ DecisionCase::OUTCOMES[$rd->outcome] }}</b>@if ($dc['judged']['off_percent'] !== null && (float) $dc['judged']['off_percent'] != 0.0)، بفارق {{ $num(ltrim($dc['judged']['off_percent'], '-')) }}٪ {{ (float) $dc['judged']['off_percent'] > 0 ? 'فوق' : 'تحت' }} المتوقع@endif. {{ $hid($rd->outcome_note) }}</p>
            <p class="wq-nil">تحرّك الرقم بعد القرار لا يثبت أن القرار هو الذي حرّكه.</p>@endif
    @else<p class="wq-nil">لم يُكتب بمَ تُقاس النتيجة. اكتبه قبل الاعتماد، فما يُكتب بعد النتيجة لا يقيسها.</p>@endif
    @if ($due && $dc['mayWrite'])
        <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="outcome"><input type="hidden" name="unit" value="{{ $rd->measure_unit }}">
            <label>القيمة الفعلية @if ($unit !== '')({{ $unit }})@endif<input class="inp mono" name="actual" inputmode="decimal" value="{{ old('actual') }}" required></label>
            <label>ما الذي أثّر فيها؟<textarea class="inp" name="note" rows="2" maxlength="2000">{{ old('note') }}</textarea></label>
            <button class="btn p" data-confirm="تسجيل النتيجة؟ تُسجَّل مرة واحدة.">سجّل النتيجة</button></form>
    @elseif ($write && $rd)
        <details class="wq-more" @if ($chosen && $rd->expected_value === null) open @endif><summary>{{ $rd->expected_value === null ? 'اكتب المتوقع' : 'عدّل المتوقع' }}</summary>
        <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="plan">
            <label>بمَ تُقاس النتيجة؟<input class="inp" name="measure" maxlength="200" value="{{ old('measure', $rd->measure) }}" placeholder="مثل: عدد العملاء الجدد في الشهر"></label>
            <label>الوحدة أو العملة<input class="inp" name="measure_unit" maxlength="40" value="{{ old('measure_unit', $rd->measure_unit) }}"></label>
            <label>القيمة الآن<input class="inp mono" name="before_value" inputmode="decimal" value="{{ old('before_value', $rd->before_value) }}"></label>
            <label>القيمة المتوقعة<input class="inp mono" name="expected_value" inputmode="decimal" value="{{ old('expected_value', $rd->expected_value) }}"></label>
            <label>الاتجاه<select class="inp" name="higher_is_better"><option value="1" @selected($rd->higher_is_better)>الأعلى أفضل</option><option value="0" @selected(! $rd->higher_is_better)>الأقل أفضل</option></select></label>
            <label>الهامش المقبول ٪<input class="inp mono" name="tolerance" inputmode="decimal" value="{{ old('tolerance', $num($rd->tolerance)) }}"></label>
            <label>يوم المراجعة<input class="inp mono" type="date" name="review_on" min="{{ today()->addDay()->toDateString() }}" value="{{ old('review_on', $rd->review_on?->toDateString()) }}"></label>
            <label>النقد المتوفر للقرار<input class="inp mono" name="cash_available" inputmode="decimal" value="{{ old('cash_available', $rd->cash_available) }}"></label>
            <label>عملة المبالغ<input class="inp" name="currency" maxlength="20" value="{{ old('currency', $rd->currency) }}"></label>
            <button class="btn p">احفظ المتوقع</button></form></details>
    @endif
</section>

<section class="wq-box"><h4>التنفيذ</h4>
    <dl class="wq-facts"><div><dt>المسؤول</dt><dd>{{ $execName ?? ($row->exec_id ? '•••' : 'غير محدد') }}</dd></div></dl>
    @if ($dc['tasks'] === null)<p class="wq-nil">لا تملك عرض المهام.</p>
    @elseif (FieldMask::hidden('tasks', 'decisionId'))<p class="wq-nil">المهام المرتبطة بهذا القرار: {{ FieldMask::TEXT }}</p>
    @elseif ($dc['tasks']->isEmpty())<p class="wq-nil {{ $draft ? '' : 'late' }}">لا مهمة مرتبطة بهذا القرار{{ $draft ? ' بعد' : '، فلا أحد ينفذه' }}.</p>
    @else@php $mum = FieldMask::hidden('tasks', 'status'); @endphp<ul class="wq-acted">@foreach ($dc['tasks']->take(8) as $t)<li class="{{ ! $mum && hub_is_closed($t->status) ? 'done' : '' }}"><a href="{{ route('m.show', ['tasks', $t->id]) }}">{{ FieldMask::title('tasks', $t) }}</a><small>{{ $mum ? FieldMask::TEXT : ($t->status ?: 'بلا حالة') }}</small></li>@endforeach</ul>@endif
    @if (hub_can(auth()->user(), 'tasks', 'a'))<div class="wq-do"><a class="btn ghost sm" href="{{ route('m.create', ['tasks', 'decisionId' => $row->id]) }}">أضف مهمة</a></div>@endif
</section>
</div>

<section class="wq-box"><h4>الدليل @if ($ev['withheld'])<small>هناك دليل لا يمكنك الاطلاع عليه</small>@endif</h4>
    <div class="wq-proof">@foreach (Evidence::ROLES as $role => $label)@php $rows = $ev['rows']->where('role', $role); @endphp
        @continue($role === 'context' && $rows->isEmpty())
        <div class="{{ $role }}"><h5>{{ $label }}</h5>
        @forelse ($rows as $e)<article class="{{ $e['stale'] ? 'old' : '' }}">
            @if ($e['link'])<a href="{{ $e['link'] }}">{{ $e['label'] }}</a>@elseif ($e['label'])<span>{{ $e['label'] }}</span>@endif
            @if ($e['figure'])<b class="mono">{{ $e['figure']['label'] }}: {{ $e['figure']['value'] }}</b>@endif
            @if ($e['url'])<a href="{{ $e['url'] }}" target="_blank" rel="noopener noreferrer">{{ parse_url($e['url'], PHP_URL_HOST) }}</a>@endif
            @if ($e['statement'])<p>{{ $e['statement'] }}</p>@endif
            <small>{{ Evidence::KINDS[$e['kind']] }}{{ ($on = $dc['options']->firstWhere('id', $e['option'])) ? '، عن «' . $on->name . '»' : '' }}{{ $e['seen_on'] ? '، شوهد ' . $e['seen_on']->toDateString() : '' }}@if ($rd?->agreed_at && $e['added_at']->gt($rd->agreed_at))، أُضيف بعد الاعتماد@endif</small>
            @if ($e['stale'])<em>{{ $e['stale'] }}</em>@endif
            @if ($dc['mayWrite'])<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="withdraw"><input type="hidden" name="evidence" value="{{ $e['id'] }}"><button class="btn ghost xs" data-confirm="سحب هذا الدليل من القرار؟">اسحبه</button></form>@endif
        </article>@empty<p class="wq-nil">{{ $role === 'supports' ? 'ما كُتب قول بلا دليل.' : 'لم يُكتب ما يعارضه. ابحثوا عنه قبل الاعتماد.' }}</p>@endforelse</div>@endforeach</div>
    @if ($dc['mayWrite'])<details class="wq-more"><summary>أسند دليلاً</summary>
        <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="evidence">
            <label>عن<select class="inp" name="option"><option value="">القرار كله</option>@foreach ($dc['options']->reject->is_nothing as $o)<option value="{{ $o->id }}" @selected(old('option') === $o->id)>{{ $o->name }}</option>@endforeach</select></label>
            <label>موقفه<select class="inp" name="role">@foreach (Evidence::ROLES as $k => $l)<option value="{{ $k }}" @selected(old('role') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>نوعه<select class="inp" name="kind">@foreach (Evidence::KINDS as $k => $l)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>رابط السجل في النظام<input class="inp mono" name="link" maxlength="500" value="{{ old('link') }}" placeholder="{{ url('m/projects') }}/…"></label>
            <label>الحقل الذي تستند إليه منه<input class="inp" name="field" maxlength="60" value="{{ old('field') }}" placeholder="مثل: الميزانية"></label>
            <label>أو رابط الصفحة العامة<input class="inp mono" type="url" name="url" maxlength="500" value="{{ old('url') }}"></label>
            <label>يوم رؤيتها<input class="inp mono" type="date" name="seen_on" max="{{ today()->toDateString() }}" value="{{ old('seen_on') }}"></label>
            <label>صالح حتى<input class="inp mono" type="date" name="valid_until" value="{{ old('valid_until') }}"></label>
            <label>ما الذي يقوله؟<textarea class="inp" name="statement" rows="2" maxlength="2000">{{ old('statement') }}</textarea></label>
            <button class="btn p">أسند الدليل</button></form></details>@endif
</section>

@if (! $draft && $dc['mayAgree'])
<details class="wq-more"><summary>أعد فتح القرار</summary><p class="wq-nil">تُفتح جولة جديدة بالخيارات نفسها ودليلها، وتبقى هذه الجولة كما اعتُمدت.</p>
    <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="reopen">
        <label>لماذا؟<textarea class="inp" name="why" rows="2" maxlength="2000" required></textarea></label><button class="btn">افتح جولة جديدة</button></form></details>
@endif
@if ($dc['before']->isNotEmpty())
<details class="wq-more"><summary>الجولات السابقة ({{ $dc['before']->count() }})</summary><ul class="wq-acted">@foreach ($dc['before'] as $p)
    <li><span>الجولة {{ $p->round }}: {{ $p->options->firstWhere('id', $p->chosen_option_id)?->name }}</span><small>{{ $states[$p->state] }}، اعتُمدت {{ $day($p->agreed_at) }}، المتوقع {{ $num($p->expected_value) }} {{ $p->measure_unit }}{{ $p->actual_value !== null ? '، وحدث ' . $num($p->actual_value) : '' }}</small></li>@endforeach</ul></details>
@endif
@if ($draft && Weights::mayPropose(auth()->user()))
<details class="wq-more" @if ($dc['waiting']) open @endif><summary>أوزان المعايير (النسخة {{ Weights::inForce()['version'] }})</summary>
    @if ($wt = $dc['waiting'])
        <p>أوزان مقترحة تنتظر الاعتماد: {{ collect(Weights::ordered($wt->weights))->map(fn ($v, $k) => Criteria::LABELS[$k] . ' ' . $num($v))->implode('، ') }}. السبب: {{ $wt->why }}</p>
        @if (Weights::mayDecide(auth()->user(), $wt))@if ($wtNo = Weights::whyNotApprove(auth()->user(), $wt))<p class="wq-nil">{{ $wtNo }}</p>@endif<div class="wq-do">@foreach (array_diff_key(['approve' => 'اعتمد الأوزان', 'refuse' => 'ارفضها'], $wtNo ? ['approve' => 1] : []) as $k => $l)<form method="POST" action="{{ route('decisions.weights') }}">@csrf<input type="hidden" name="id" value="{{ $wt->id }}"><input type="hidden" name="do" value="{{ $k }}"><button class="btn {{ $k === 'approve' ? 'p' : 'ghost' }}">{{ $l }}</button></form>@endforeach</div>
        @else<p class="wq-nil">يعتمدها شخص غير الذي اقترحها، ومعه راية الاعتماد.</p>@endif
    @else
        <p class="wq-nil">تسري على كل القرارات المفتوحة بعد أن يعتمدها شخص آخر، ولا تغيّر قراراً نافذاً. مجموعها 100.</p>
        <form method="POST" action="{{ route('decisions.weights') }}" class="wq-invite">@csrf
            @foreach (Criteria::LABELS as $k => $l)<label>{{ $l }}<input class="inp mono" name="weights[{{ $k }}]" inputmode="decimal" value="{{ old('weights.' . $k, $num($by['weights'][$k])) }}" required></label>@endforeach
            <label>لماذا؟<textarea class="inp" name="why" rows="2" maxlength="1000" required></textarea></label><button class="btn">اقترح الأوزان</button></form>
    @endif</details>
@endif
</section>
@endif
@include('ai.workforce._voices', ['module' => 'decisions'])
