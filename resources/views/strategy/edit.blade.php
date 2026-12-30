@extends('layouts.app')
@section('title', 'كتابة الخطة')
@section('content')
@php
    use App\Support\Insights\Strategy\{PlanDesk, PlanStanding};
    $post = route('strategy.act', $p->id);
    $was = fn (string $do, ?string $key, string $f, $now = null) => old('do') === $do && old('key') === $key ? old($f) : $now;
    $open = fn (string $do, ?string $key) => old('do') === $do && old('key') === $key;
    $coin = PlanDesk::CURRENCIES;
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🧭</span><div><h2>{{ $p->name }}</h2><p>النسخة {{ $v->version }}، مسودة. {{ $v->version > 1 ? 'النافذةُ تبقى حتى تُعتمد هذه.' : 'لا تسري حتى تُعتمد.' }}</p></div><div class="spacer"></div><a class="btn ghost" href="{{ route('strategy.show', $p->id) }}">أين نحن منها</a></div>

@if ($lacks)<div class="wq-say"><b>قبل الإرسال:</b> {{ implode(' ', $lacks) }}</div>
@else<div class="wq-next"><p>اكتملت المسودة. تُحفظ الأهدافُ كما هي الآن، ويعتمدها شخصٌ لم يكتب فيها.</p><div><form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="submit"><button class="btn p">أرسلها للاعتماد</button></form></div></div>@endif

<section class="wq-box" id="frame"><h4>إلى أين</h4>
    <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="frame">
        @if ($v->version === 1)<label>اسم الخطة<input class="inp" name="name" maxlength="200" value="{{ $was('frame', null, 'name', $p->name) }}" required></label>@endif
        <label>من<input class="inp mono" type="date" name="starts_on" value="{{ $was('frame', null, 'starts_on', $v->starts_on->toDateString()) }}" required></label>
        <label>إلى<input class="inp mono" type="date" name="ends_on" value="{{ $was('frame', null, 'ends_on', $v->ends_on->toDateString()) }}" required></label>
        <label>صاحب الخطة<select class="inp" name="owner_id"><option value="">غير محدد</option>@foreach ($people as $id => $n)<option value="{{ $id }}" @selected($was('frame', null, 'owner_id', $v->owner_id) === $id)>{{ $n }}</option>@endforeach</select></label>
        <label class="wide">أين نريد أن نكون في نهايتها؟<textarea class="inp" name="aim" rows="3" maxlength="3000">{{ $was('frame', null, 'aim', $v->aim) }}</textarea></label>
        @if ($v->version > 1)<label class="wide">لماذا نغيّر الخطة؟<textarea class="inp" name="because" rows="2" maxlength="3000">{{ $was('frame', null, 'because', $v->because) }}</textarea></label>
        <label class="wide">ما الذي نتركه أو نؤخّره لأجل هذا التغيير؟<textarea class="inp" name="trade_off" rows="2" maxlength="3000">{{ $was('frame', null, 'trade_off', $v->trade_off) }}</textarea></label>@endif
        <button class="btn p">احفظ</button></form></section>

<section class="sl-src" id="points"><h3>أين نحن الآن</h3>
    @if ($analysis['suggested'])<div class="wq-say wn"><b>مسودةٌ كتبها الذكاء من سجلاتكم.</b> لا يدخل بندٌ منها في الخطة حتى تقبله.</div>
    <div class="wq-proof"><div>@foreach ($analysis['suggested'] as $x)<article><p><b>{{ PlanDesk::PLACES[$x['kind']][$x['place']] }}</b> {{ $x['text'] }}</p>
        <small>من: @foreach ($x['evidence']['rows'] as $e)<a href="{{ $e['link'] }}">{{ $e['label'] }}</a>{{ $loop->last ? '' : '، ' }}@endforeach{{ $x['evidence']['withheld'] ? ' وسجلٌّ لا يظهر لحسابك' : '' }}</small>
        <div class="wq-do"><form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="accept"><input type="hidden" name="key" value="{{ $x['key'] }}"><button class="btn p sm">اقبله</button></form>
            <form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="drop"><input type="hidden" name="part" value="points"><input type="hidden" name="key" value="{{ $x['key'] }}"><button class="btn ghost sm">احذفه</button></form></div></article>@endforeach</div></div>@endif
    @if ($analysis['all'])@include('strategy._analysis', ['tools' => $post])@endif
    <div class="wq-do">
        <details class="wq-more" @if (! $analysis['all'] || $open('points', null)) open @endif><summary>أضف بنداً</summary>@foreach (PlanDesk::PLACES as $kind => $places)
            <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="points"><input type="hidden" name="kind" value="{{ $kind }}">
                <label>{{ $kind === 'swot' ? 'داخل الشركة وحولها' : 'عاملٌ من خارجها' }}<select class="inp" name="place">@foreach ($places as $k => $l)<option value="{{ $k }}" @selected(old('kind') === $kind && $was('points', null, 'place') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label class="wide">البند<textarea class="inp" name="text" rows="2" maxlength="1000" required>{{ old('kind') === $kind ? $was('points', null, 'text') : '' }}</textarea></label><button class="btn p">أضفه</button></form>@endforeach
            <p class="wq-nil">بعد إضافته أسند إليه دليلاً. وبلا دليلٍ يُعرض رأياً.</p></details>
        @if ($ai)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="suggest"><button class="btn" data-confirm="تُرسل عناوينُ أهداف هذه الشركة ومشاريعها ومشاكلها التي تقرؤها إلى مزوّد الذكاء، بلا مبالغ. متابعة؟">اكتب مسودة من سجلاتنا</button></form>@endif
    </div></section>

<section class="sl-src" id="goals"><h3>الأهداف</h3><p class="wq-nil">من سجل الأهداف. تقدمُها يُحسب من نتائجها الرئيسية، ولا يُكتب هنا.</p>
    @if ($goals->isNotEmpty())<ul class="wq-acted">@foreach ($goals as $g)<li><span>@isset($objectives[$g->objective_id])<a href="{{ route('m.show', ['okrs', $g->objective_id]) }}">{{ $objectives[$g->objective_id] }}</a>@elseهدفٌ لا يظهر لحسابك@endisset</span><small>{{ $g->why }}</small>
        <form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="drop"><input type="hidden" name="part" value="goals"><input type="hidden" name="key" value="{{ $g->key }}"><button class="btn ghost sm" data-confirm="إخراج هذا الهدف من الخطة؟ يبقى في سجل الأهداف.">أخرجه من الخطة</button></form></li>@endforeach</ul>@endif
    @php $free = array_diff_key($objectives, array_flip($goals->pluck('objective_id')->all())); @endphp
    <div class="wq-do">@if ($free)<details class="wq-more" @if ($goals->isEmpty() || $open('goals', null)) open @endif><summary>أضف هدفاً</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="goals">
        <label>الهدف<select class="inp" name="objective_id" required><option value="">اختر</option>@foreach ($free as $id => $n)<option value="{{ $id }}" @selected($was('goals', null, 'objective_id') === $id)>{{ $n }}</option>@endforeach</select></label>
        <label>لماذا هو في الخطة؟<input class="inp" name="why" maxlength="1000" value="{{ $was('goals', null, 'why') }}"></label><button class="btn p">أضفه</button></form></details>@endif
        @if (hub_can(auth()->user(), 'okrs', 'a'))<a class="btn {{ $free ? 'ghost' : '' }}" href="{{ route('m.create', ['okrs', 'companyId' => $p->company_id]) }}">اكتب هدفاً جديداً</a>@endif</div></section>

@if ($metrics || $measures->isNotEmpty())<section class="sl-src" id="measures"><h3>المؤشرات المالية</h3><p class="wq-nil">تكتب الهدفَ وحدَه. القيمةُ تُقرأ من مبيعات الشركة أو دفاترها.</p>
    @if ($measures->isNotEmpty())<ul class="wq-acted">@foreach ($measures as $m)@php $see = isset($metrics[$m->metric]); @endphp<li><span>{{ $see ? PlanStanding::METRICS[$m->metric][0] . '، ' . PlanStanding::SPANS[$m->span] : 'مؤشر مالي لا يظهر لحسابك' }}</span><small>@if ($see)<bdi>{{ \App\Support\Money\Money::group((string) PlanStanding::plain($m->target)) }}</bdi> {{ $coin[$m->currency] ?? $m->currency }}@endif</small>
        @if ($see)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="drop"><input type="hidden" name="part" value="measures"><input type="hidden" name="key" value="{{ $m->key }}"><button class="btn ghost sm" data-confirm="حذف هذا المؤشر من المسودة؟">احذفه</button></form>@endif</li>@endforeach</ul>@endif
    @if ($metrics)<div class="wq-do"><details class="wq-more" @if ($open('measures', null)) open @endif><summary>أضف مؤشراً</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="measures">
        <label>المؤشر<select class="inp" name="metric">@foreach ($metrics as $k => $m)<option value="{{ $k }}" @selected($was('measures', null, 'metric') === $k)>{{ $m[0] }}</option>@endforeach</select></label>
        <label>المدة<select class="inp" name="span">@foreach (PlanStanding::SPANS as $k => $l)<option value="{{ $k }}" @selected($was('measures', null, 'span') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label>الهدف<input class="inp mono" name="target" inputmode="decimal" value="{{ $was('measures', null, 'target') }}" required></label>
        <label>العملة<select class="inp" name="currency">@foreach ($coin as $k => $l)<option value="{{ $k }}" @selected($was('measures', null, 'currency') === $k)>{{ $l }}</option>@endforeach</select></label><button class="btn p">أضفه</button></form></details></div>@endif</section>@endif

<section class="sl-src" id="initiatives"><h3>ماذا نفعل</h3><p class="wq-nil">لكلِّ مبادرة مسؤولٌ وموعد. وتقدمُها يُقرأ من مشروعها بعد ربطه.</p>
    @foreach ($initiatives as $i)<details class="wq-more" @if ($open('initiatives', $i->key)) open @endif><summary>{{ $i->name }}@if (! $i->person_id || ! $i->due_on) (ينقصها {{ ! $i->person_id ? 'مسؤول' : '' }}{{ ! $i->person_id && ! $i->due_on ? ' و' : '' }}{{ ! $i->due_on ? 'موعد' : '' }})@endif</summary>@include('strategy._initiative', ['i' => $i])
        <form method="POST" action="{{ $post }}" class="wq-do">@csrf<input type="hidden" name="do" value="drop"><input type="hidden" name="part" value="initiatives"><input type="hidden" name="key" value="{{ $i->key }}"><button class="btn ghost sm" data-confirm="حذف هذه المبادرة من المسودة؟">احذف المبادرة</button></form></details>@endforeach
    <details class="wq-more" @if ($initiatives->isEmpty() || $open('initiatives', null)) open @endif><summary>أضف مبادرة</summary>@include('strategy._initiative', ['i' => null])</details></section>
@if ($mayCancel)<details class="wq-more" @if (old('do') === 'cancel') open @endif><summary>ألغِ هذه المسودة</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="cancel"><label>لماذا؟<textarea class="inp" name="why" rows="2" maxlength="2000" required>{{ old('do') === 'cancel' ? old('why') : '' }}</textarea></label><button class="btn" data-confirm="إلغاء المسودة؟ {{ $v->version > 1 ? 'الخطةُ النافذة تبقى كما هي.' : 'تنتهي الخطة ولا تُستأنف.' }}">ألغِ المسودة</button></form></details>@endif
@endsection
