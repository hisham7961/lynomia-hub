{{-- الفرصةُ وورقةُ جدواها: درجتُها وكيف حُسبت، وما نعرف وما لا نعرف، وما تصير إليه. يتوقع $row (الفكرة) --}}
@php
    use App\Support\Insights\Decisions\{Criteria, Evidence}; use App\Support\Insights\Strategy\{ChanceDesk, PlanDesk, PlanStanding}; use App\Support\Money\Money;
    $op = ChanceDesk::page(auth()->user(), $row);
@endphp
@if ($op)
@php
    [$pp, $s] = [$op['paper'], $op['score']]; $post = route('opportunities.act', $row->id);
    $fig = fn ($v) => $v === null ? 'لا نعرف' : ($op['money'] ? Money::group((string) PlanStanding::plain($v)) . ' ' . (PlanDesk::CURRENCIES[$pp->currency] ?? '') : '•••');
    $was = fn (string $f, $now = null) => old('do') === 'paper' ? old($f) : ($pp?->$f ?? $now);
    $cid = $pp->company_id ?? old('company_id', array_key_first($op['companies']));
    $mine = $op['mayWrite'] && hub_field_mode(auth()->user(), 'okrs', 'title') !== 'hide' ? (hub_read('okrs', auth()->user())?->whereIn('company_id', $pp ? [$pp->company_id] : array_keys($op['companies']))->orderBy('title')->orderBy('id')->limit(300)->pluck('title', 'id')->all() ?? []) : [];
    $drafts = $pp ? ChanceDesk::drafts(auth()->user(), (string) $pp->company_id) : [];
@endphp
<section class="wq-case" id="paper">
<header class="wq-h"><h3>ورقة الجدوى</h3><p>@if ($pp)<b>{{ $op['companies'][$pp->company_id] ?? '' }}</b><b>النسخة {{ $op['versions'] }}، <bdi>{{ $pp->created_at->toDateString() }}</bdi></b>@endif</p></header>
@if ($pp && $op['gaps'])<div class="wq-say"><b>ما لا نعرفه بعد:</b> {{ implode(' ', $op['gaps']) }}</div>@elseif (! $pp)<p class="wq-nil">لم تُكتب بعد. الورقةُ تقول ما نعرف عن الفرصة وما لا نعرف، وبها تُرتَّب مع غيرها.</p>@endif

<div class="wq-opts tblwrap"><table><caption>{{ $s['score'] !== null ? 'الدرجة ' . $s['score'] . ' من 100' : 'بلا درجة: المعروفُ ' . $s['coverage'] . ' من مئة، والأقل ' . $s['least'] }}<span>أوزان النسخة {{ $s['version'] }}.@if ($s['missing']) الناقص: {{ implode('، ', $s['missing']) }}.@endif</span></caption>
    <thead><tr><th scope="col">المعيار</th><th scope="col">الدرجة</th><th scope="col">تضيف</th><th scope="col">لماذا</th></tr></thead>
    <tbody>@foreach ($s['parts'] as $x)<tr><th scope="row">{{ $x['label'] }}<small>{{ PlanStanding::plain($x['weight']) }}٪</small></th><td class="mono">{{ $x['value'] === null ? 'لا نعرف' : PlanStanding::plain($x['value']) }}</td><td class="mono">{{ $x['adds'] === null ? '—' : PlanStanding::plain($x['adds']) }}</td><td><small>{{ $x['why'] }}</small></td></tr>@endforeach</tbody></table></div>

@if ($pp)
<div class="wq-ws">
<section class="wq-box"><h4>ما نعرف</h4>
    <dl class="wq-facts"><div><dt>تدرّ على الأقل</dt><dd class="mono">{{ $fig($pp->gain_low) }}</dd></div><div><dt>تكلّف على الأكثر</dt><dd class="mono">{{ $fig($pp->cost_high) }}</dd></div>@if ($pp->months)<div><dt>خلال</dt><dd>{{ \App\Support\Platform\Counted::of((int) $pp->months, 'month') }}</dd></div>@endif
        <div><dt>تخدم</dt><dd>{{ $pp->serves === 'none' ? 'لا هدفَ بعينه' : ($pp->serves === null ? 'لا نعرف' : ($op['goal'] ?? 'هدفاً لا يظهر لحسابك')) }}</dd></div></dl>
    @if (filled($pp->figures_from) && $op['money'])<p class="wq-nil">الرقمان تقديرٌ لا قياس. مصدرُهما: {{ $pp->figures_from }}</p>@endif
    @if (filled($pp->known))<p>{{ $pp->known }}</p>@endif</section>
<section class="wq-box"><h4>ما لا نعرف</h4>
    <p>{{ $pp->unknown ?: 'لم يُكتب.' }}</p>@if (filled($pp->find_out))<p class="wq-nil"><b>كيف نعرفه:</b> {{ $pp->find_out }}</p>@endif
    @if (filled($pp->risk))<p class="wq-nil"><b>أشدُّ خطر:</b> {{ $pp->risk }}، احتماله {{ Criteria::GRADES[$pp->risk_likelihood] ?? '؟' }} وأثره {{ Criteria::GRADES[$pp->risk_effect] ?? '؟' }}</p>@endif</section>
</div>
<section class="wq-box"><h4>الدليل @if ($op['evidence']['withheld'])<small>هناك دليل لا يمكنك الاطلاع عليه</small>@endif</h4><div class="wq-proof"><div>
    @forelse ($op['evidence']['rows'] as $e)<article class="{{ $e['stale'] ? 'old' : '' }}">@if ($e['link'])<a href="{{ $e['link'] }}">{{ $e['label'] }}</a>@endif @if ($e['url'])<a href="{{ $e['url'] }}" target="_blank" rel="noopener noreferrer">{{ parse_url($e['url'], PHP_URL_HOST) }}</a>@endif @if ($e['statement'])<p>{{ $e['statement'] }}</p>@endif
        <small>{{ Evidence::ROLES[$e['role']] }}، {{ Evidence::KINDS[$e['kind']] }}</small>@if ($e['stale'])<em>{{ $e['stale'] }}</em>@endif
        @if ($op['mayWrite'])<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="withdraw_evidence"><input type="hidden" name="evidence" value="{{ $e['id'] }}"><button class="btn ghost xs" data-confirm="سحب هذا الدليل؟">اسحبه</button></form>@endif</article>
    @empty<p class="wq-nil">ما كُتب قولٌ بلا دليل.</p>@endforelse</div></div>
    @if ($op['mayWrite'])<details class="wq-more" @if (old('do') === 'evidence') open @endif><summary>أسند دليلاً</summary>@include('partials.evidence_form', ['do' => 'evidence', 'key' => null])</details>@endif</section>
<section class="wq-box"><h4>ما صارت إليه</h4>
    @if ($op['initiative'])<p>مبادرةٌ في <a href="{{ $op['initiative']['url'] }}">{{ $op['initiative']['name'] }}</a>.</p>@endif
    @if ($op['decision'])<p>قرار: <a href="{{ $op['decision']['url'] }}">{{ $op['decision']['name'] }}</a>.</p>@endif
    @foreach ($op['was'] as $x)<p class="wq-nil">{{ $loop->first ? 'رُقّيت' : 'ثم رُقّيت' }} في <bdi>{{ $x['on'] }}</bdi> {{ $x['score'] === null ? 'بلا درجة' : 'ودرجتُها ' . $x['score'] . ' من 100' }}، بأوزان النسخة {{ $x['version'] }} وورقتها {{ $x['paper'] }}.</p>@endforeach
    @if ($op['project'])<p>لها مشروعٌ قائم، وتدخل الخطةَ به.</p>@endif
    @if (! $op['initiative'] && ! $op['decision'] && ! $op['project'])<p class="wq-nil">لا شيء بعد.{{ $op['gaps'] ? ' أكمل ما ينقص الورقةَ أولاً.' : '' }}</p>@endif
    @if ($op['mayWrite'] && ! $op['gaps'])<div class="wq-do">
        @if (! $op['initiative'] && $drafts)<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="initiative"><label>في مسودة<select class="inp" name="plan_id">@foreach ($drafts as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></label><button class="btn p">اجعلها مبادرة</button></form>@endif
        @if ($op['mayDecide'])<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="decision"><button class="btn">اعرضها للقرار</button></form>@endif</div>
        @if (! $op['initiative'] && ! $drafts)<p class="wq-nil">لا مسودةَ خطةٍ مفتوحة لهذه الشركة لتدخلها مبادرة.</p>@endif @endif</section>
@endif

@if ($op['mayWrite'])
<details class="wq-more" @if (! $pp || old('do') === 'paper') open @endif><summary>{{ $pp ? 'اكتب نسخةً جديدة' : 'اكتب الورقة' }}</summary>
<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="paper">
    @if ($pp || count($op['companies']) === 1)<input type="hidden" name="company_id" value="{{ $cid }}">@else<label>لأيِّ شركة؟<select class="inp" name="company_id">@foreach ($op['companies'] as $id => $n)<option value="{{ $id }}" @selected($cid === $id)>{{ $n }}</option>@endforeach</select></label>@endif
    @if ($op['money'])<label>تدرّ على الأقل<input class="inp mono" name="gain_low" inputmode="decimal" value="{{ PlanStanding::plain(old('do') === 'paper' ? null : $pp?->gain_low) ?? old('gain_low') }}"></label>
    <label>تكلّف على الأكثر<input class="inp mono" name="cost_high" inputmode="decimal" value="{{ PlanStanding::plain(old('do') === 'paper' ? null : $pp?->cost_high) ?? old('cost_high') }}"></label>
    <label>العملة<select class="inp" name="currency">@foreach (PlanDesk::CURRENCIES as $k => $l)<option value="{{ $k }}" @selected($was('currency') === $k)>{{ $l }}</option>@endforeach</select></label>
    <label>من أين الرقمان؟<input class="inp" name="figures_from" maxlength="300" value="{{ $was('figures_from') }}"></label>@endif
    <label>خلال كم شهراً؟<input class="inp mono" name="months" inputmode="numeric" value="{{ $was('months') }}"></label>
    <label>تخدم هدفاً؟<select class="inp" name="serves"><option value="">لا نعرف بعد</option><option value="goal" @selected($was('serves') === 'goal')>نعم، هذا الهدف</option><option value="none" @selected($was('serves') === 'none')>لا</option></select></label>
    <label>الهدف<select class="inp" name="objective_id"><option value="">—</option>@foreach ($mine as $id => $n)<option value="{{ $id }}" @selected($was('objective_id') === $id)>{{ $n }}</option>@endforeach</select></label>
    <label class="wide">أشدُّ ما قد يُفشلها<input class="inp" name="risk" maxlength="300" value="{{ $was('risk') }}"></label>
    @foreach (['risk_likelihood' => 'احتماله', 'risk_effect' => 'أثره'] as $k => $l)<label>{{ $l }}<select class="inp" name="{{ $k }}"><option value="">—</option>@foreach (Criteria::GRADES as $g => $n)<option value="{{ $g }}" @selected($was($k) === $g)>{{ $n }}</option>@endforeach</select></label>@endforeach
    @foreach (['known' => 'ما الذي نعرفه؟', 'unknown' => 'ما الذي لا نعرفه؟', 'find_out' => 'كيف نعرفه، ومتى؟'] as $k => $l)<label class="wide">{{ $l }}<textarea class="inp" name="{{ $k }}" rows="2" maxlength="3000">{{ $was($k) }}</textarea></label>@endforeach
    <button class="btn p">احفظ الورقة</button></form></details>
@endif
</section>
@endif
@include('value._record')
