@extends('layouts.app')
@section('title', $p->name)
@section('content')
@php
    use App\Support\Insights\Strategy\{PlanAccess, PlanPage, PlanReviewing, PlanStanding};
    $v = $now['version']; $post = route('strategy.act', $p->id); $live = $v->state === 'in_force' && $p->state === 'in_force';
    $late = array_values(array_filter($now['lines'], fn ($l) => in_array($l['state'], PlanStanding::LATE, true)));
    $rest = array_values(array_filter($now['lines'], fn ($l) => ! in_array($l['state'], PlanStanding::LATE, true)));
    $extra = ['p' => $p, 'projects' => $projects, 'linkable' => $linkable, 'mayWrite' => $mayWrite, 'budgets' => $budgets];
    $waiting = $latest->state === 'waiting' && $p->state !== 'ended'; $draft = $latest->state === 'draft' && $p->state !== 'ended';
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🧭</span><div><h2>{{ $p->name }}</h2>
    <p>{{ $p->company->name_ar }}، من <bdi>{{ $v->starts_on->toDateString() }}</bdi> إلى <bdi>{{ $v->ends_on->toDateString() }}</bdi>. النسخة {{ $v->version }}، {{ $p->state === 'ended' ? 'انتهت' : PlanPage::VERSION[$v->state] }}{{ $v->owner ? '. صاحبها ' . $v->owner->name : '' }}</p></div><div class="spacer"></div>
    @if ($mayWrite && $draft)<a class="btn {{ $live ? '' : 'p' }}" href="{{ route('strategy.edit', $p->id) }}">{{ $live ? 'أكمل النسخة ' . $latest->version : 'أكمل المسودة' }}</a>
    @elseif ($mayWrite && $live && ! $waiting)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="next"><button class="btn">غيّر الخطة</button></form>@endif
</div>

@if ($waiting)
<div class="wq-next"><p>النسخة {{ $latest->version }} تنتظر الاعتماد.@if ($latest->version > 1) <a href="{{ route('strategy.difference', [$p->id, 'to' => $latest->version]) }}">ما الذي تغيّر فيها؟</a>@endif</p><div>
    @if ($mayDecide)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="approve"><button class="btn p" data-confirm="اعتماد الخطة؟ بعده لا تُعدَّل إلا بنسخةٍ جديدة.{{ PlanAccess::wrote(auth()->user(), $latest) ? ' كتبتَ فيها بنفسك، ويُسجَّل ذلك.' : '' }}">اعتمد الخطة</button></form>
    @else<span>يعتمدها من يحمل راية الاعتماد ولم يكتب فيها</span>@endif
    @if ($mayWrite && PlanAccess::wrote(auth()->user(), $latest))<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="withdraw"><button class="btn">استردّها للتعديل</button></form>@endif</div></div>
@if ($mayDecide)<details class="wq-more"><summary>أعدها للتعديل</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="return"><label>ما الذي ينقصها؟<textarea class="inp" name="note" rows="2" maxlength="2000" required>{{ old('do') === 'return' ? old('note') : '' }}</textarea></label><button class="btn">أعدها</button></form></details>@endif
@elseif ($draft && filled($latest->decided_note))<p class="wq-say wn"><b>أُعيدت للتعديل:</b> {{ $latest->decided_note }}</p>
@endif

<section class="sl-change" aria-labelledby="st-now"><h3 id="st-now">أين نحن منها اليوم</h3>
    <p class="sl-fig">{{ $now['sentence'] }}</p>
    <dl class="sl-two"><div><dt>مضى من المدة <small>{{ $now['gone'] }}٪</small></dt><dd><i style="--w:{{ $now['gone'] }}%"></i></dd></div></dl>
    @if (filled($v->aim))<p class="sl-note"><b>إلى أين:</b> {{ $v->aim }}</p>@endif
    @if (! $live && $p->state !== 'ended')<p class="wq-nil">هذه مسودة لم تُعتمد، وأرقامُها من السجلات الآن.</p>@endif
    @if ($p->state === 'ended')<p class="sl-note"><b>أُنهيت:</b> {{ $p->ended_why }}</p>@endif
</section>

@if ($late)<section class="sl-why" aria-labelledby="st-late"><h3 id="st-late">ما الذي تأخر</h3><p class="sub">الشريطُ ما تحقق، والعلامةُ ما كان يُنتظر حتى اليوم لو مضى العمل بالتساوي.</p>@include('strategy._lines', ['lines' => $late])</section>@endif
@if ($rest)<section class="sl-why" aria-labelledby="st-rest"><h3 id="st-rest">{{ $late ? 'بقية الخطة' : 'ما في الخطة' }}</h3>@if (! $late)<p class="sub">الشريطُ ما تحقق، والعلامةُ ما كان يُنتظر حتى اليوم لو مضى العمل بالتساوي.</p>@endif @include('strategy._lines', ['lines' => $rest])</section>@endif

@if ($live && $mayWrite && ! $reviewed)
<section class="sl-next" id="review"><h3>{{ $due['late'] ? 'حان موعد المراجعة' : 'راجع الخطة' }}</h3><p>تُحفظ أرقامُ اليوم كما هي، وتبقى للمقارنة. {{ $late ? 'اكتب لماذا تأخر كلُّ ما تأخر.' : '' }}@if ($due['on'] && ! $due['late']) الموعدُ القادم <bdi>{{ $due['on'] }}</bdi>.@endif</p>
    <details class="sl-task" @if ($due['late'] || old('do') === 'review') open @endif><summary>سجّل مراجعة اليوم</summary>
    <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="review">
        @foreach (PlanReviewing::asks($now['lines']) as $key => $name)<label class="wide">لماذا تأخر «{{ $name }}»؟<input class="inp" name="why[{{ $key }}]" maxlength="1000" value="{{ old('why.' . $key) }}" required></label>@endforeach
        <label class="wide">خلاصة المراجعة<textarea class="inp" name="note" rows="2" maxlength="3000">{{ old('do') === 'review' ? old('note') : '' }}</textarea></label>
        <label>المراجعة التالية<input class="inp mono" type="date" name="next_on" min="{{ today()->addDay()->toDateString() }}" value="{{ old('next_on', today()->addMonth()->toDateString()) }}"></label>
        <button class="btn p">احفظ المراجعة</button></form></details></section>
@endif

@if ($reviews->isNotEmpty())<section class="sl-src" aria-labelledby="st-rev"><h3 id="st-rev">المراجعات</h3><ul class="wq-acted">@foreach ($reviews as $r)
    <li><a href="{{ route('strategy.review', [$p->id, $r->id]) }}"><bdi>{{ $r->on_day->toDateString() }}</bdi></a><small>{{ \App\Support\Insights\Strategy\PlanView::sentence(\App\Support\Insights\Strategy\PlanView::lines(auth()->user(), (string) $p->company_id, $r->lines)) }}</small></li>@endforeach</ul></section>@endif

<section class="sl-src" aria-labelledby="st-an"><h3 id="st-an">على ماذا بُنيت</h3>
    <p class="wq-nil">{{ $analysis['all'] ? "في التحليل {$analysis['all']} من البنود، منها {$analysis['proven']} بدليلٍ يمكن فتحه. الباقي رأيٌ أو بلا دليل." : 'لم يُكتب تحليلٌ بعد.' }}</p>
    @if ($analysis['all'])@include('strategy._analysis', ['tools' => null])@endif</section>

@php $versions = $p->versions()->get(); @endphp
<section class="sl-src" aria-labelledby="st-ver"><h3 id="st-ver">النسخ</h3><ul class="wq-acted">@foreach ($versions->reverse() as $x)
    <li><span>النسخة {{ $x->version }}: {{ PlanPage::VERSION[$x->state] }}@if ($x->version > 1) <a href="{{ route('strategy.difference', [$p->id, 'to' => $x->version]) }}">الفرق عمّا قبلها</a>@endif</span><small>@if ($x->decided_at && in_array($x->state, ['in_force', 'replaced'], true))اعتُمدت <bdi>{{ $x->decided_at->toDateString() }}</bdi>@endif {{ $x->because ? '. ' . $x->because : '' }}</small></li>@endforeach</ul>
    @if ($live && $mayWrite && hub_flag(auth()->user(), 'approve'))<details class="wq-more"><summary>أنهِ الخطة</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="end"><label>لماذا تنتهي الآن؟<textarea class="inp" name="why" rows="2" maxlength="2000" required></textarea></label><button class="btn" data-confirm="إنهاء الخطة؟ تبقى للقراءة ولا تُستأنف.">أنهِ الخطة</button></form></details>@endif</section>
@endsection
