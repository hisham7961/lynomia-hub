@extends('layouts.app')
@section('title', 'مركز الأخطاء')
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span><b>مركز الأخطاء والسجلات</b></nav>
        <h2>🐞 مركز الأخطاء والسجلات</h2>
        <div class="sub">استثناءات PHP وأخطاء API والمتصفح والطلبات البطيئة — كلُّ عطلٍ مرةً واحدة بعدّاده</div>
    </div>
    <a class="btn ghost sm" href="{{ route('errors.logs') }}">📜 بحث السجلّ</a>
    <a class="btn ghost sm" href="{{ route('ops.index') }}">🖥️ مركز التشغيل ←</a>
</div>

{{-- (WP-3.4) لوحُ الأعطال — كلُّ رقمٍ من القارئ الواحد ErrorStats. «—» تعني أن
     المصدر (عمود/جدول) لم يُرحَّل بعد: صراحةٌ لا صفرٌ كاذب. --}}
@php
    $n = fn ($v) => is_null($v) ? '—' : number_format($v);
    $kindL = ['php' => 'استثناء PHP', 'api' => 'خطأ API', 'js' => 'خطأ متصفح', 'slow' => 'طلب بطيء'];
    $sevT = ['CRITICAL' => 't-bad', 'HIGH' => 't-bad', 'ERROR' => 't-wn'];
@endphp
<section class="tc-wall tc-fz" aria-label="وضع الأعطال الآن">
    <div class="now {{ ($stats['open'] ?? 0) ? 't-bad' : 't-ok' }}">
        <b data-card="open">{{ $n($stats['open']) }}</b>
        <span>خطأ مفتوح — منها <b data-card="new_status">{{ $stats['new_status'] }}</b> خطأ جديد لم يُراجَع</span>
    </div>
    <dl>
        @foreach ([['critical', 'حرج غير محلول', 'المتجاهَل يبقى محسوباً', true], ['regressions', 'عاد بعد حلّه', 'انحدار', true], ['new24', 'بصمة جديدة', 'خلال ٢٤ ساعة', false], ['hits24', 'مرة تكرار', 'خلال ٢٤ ساعة، من العيّنات', false], ['users24', 'مستخدماً متأثراً', 'خلال ٢٤ ساعة، من العيّنات', false]] as [$c, $l, $w, $hot])
            <div class="{{ $hot && ($stats[$c] ?? 0) ? 't-bad' : 't-g' }}"><dd data-card="{{ $c }}">{{ $n($stats[$c]) }}</dd><dt>{{ $l }}<small>{{ $w }}</small></dt></div>
        @endforeach
    </dl>
    <div class="time">
        <header><h3>الأخطاء عبر الزمن</h3><small>{{ $range->label() }} · كلُّ وقوعٍ في {{ $chart['unit'] === 'hour' ? 'ساعته' : 'يومه' }} من العيّنات</small></header>
        @if (! $chart['ok'])
            <p class="tc-none">جدول عيّنات الوقوع غير متاح بعد — الرسم يبدأ بعد ترحيله.</p>
        @elseif ($chart['total'] === 0)
            <p class="tc-none">لا وقوعات معيَّنة خلال هذا المدى — العيّنات تُلتقط من لحظة تفعيلها فصاعداً.</p>
        @else
            <div class="bars" data-chart="errors-over-time" role="img" aria-label="وقوعات الأخطاء عبر الزمن — {{ $chart['total'] }} وقوعاً">
                @foreach ($chart['buckets'] as $b)<i class="{{ $b['n'] ? 'on' : '' }}" style="--v:{{ (int) round($b['n'] * 100 / $chart['max']) }}%" title="{{ $b['at']->format($chart['unit'] === 'hour' ? 'Y-m-d H:00' : 'Y-m-d') }} — {{ $b['n'] }} وقوعاً"></i>@endforeach
            </div>
            <p class="ends"><bdi class="mono ltr">{{ $range->from->format('Y-m-d H:i') }}</bdi><span>{{ number_format($chart['total']) }} وقوعاً · أعلى {{ $chart['unit'] === 'hour' ? 'ساعة' : 'يوم' }} {{ number_format($chart['max']) }}</span><bdi class="mono ltr">{{ $range->to->format('Y-m-d H:i') }}</bdi></p>
        @endif
    </div>
</section>
@include('partials.timerange', ['range' => $range])

{{-- المصدر: أربعةُ مجارٍ، وكلٌّ منها مرشِّحٌ يضيّق اللوح --}}
<nav class="tc-src" aria-label="الأعطال حسب مصدرها">
    @foreach ($kindL as $kk => $kl)
        <a href="{{ $k === $kk ? request()->fullUrlWithoutQuery(['k', 'page']) : request()->fullUrlWithQuery(['k' => $kk, 'page' => null]) }}" @if ($k === $kk) aria-current="true" @endif><b data-card="kind-{{ $kk }}">{{ number_format($stats['kinds'][$kk] ?? 0) }}</b><span>{{ $kl }} مفتوح</span></a>
    @endforeach
</nav>

{{-- الصنف والشدّة للمفتوح فقط (المحلول والمتجاهَل محسومان) --}}
@if ($taxonomy && collect($donuts['category'])->sum('value') > 0)
    <div class="tc-share">
        @foreach (['severity' => 'المفتوح حسب الشدّة', 'category' => 'المفتوح حسب الصنف'] as $dk => $dl)
            @php $sum = max(1, collect($donuts[$dk])->sum('value')); @endphp
            <section><h3>{{ $dl }}</h3>
                <ul>@foreach ($donuts[$dk] as $s)<li style="--w:{{ round($s['value'] * 100 / $sum) }}%"><span>{{ $s['label'] }}</span><i aria-hidden="true"></i><b>{{ $s['value'] }}</b></li>@endforeach</ul>
            </section>
        @endforeach
    </div>
@endif

<form class="tc-sift tc-sift5" method="GET">
        <label class="vh" for="fq">بحث</label>
        <input class="inp" id="fq" name="q" value="{{ $q }}" placeholder="🔎 ابحث في الرسالة أو الملف أو الرابط">
        <label class="vh" for="fst">تصفية بالحالة</label>
        <select class="inp" id="fst" name="st" data-submit-on-change>
            <option value="">كل الحالات</option>
            {{-- (WP-3.3) الحالاتُ الخمس من خريطة IssueState (الطور ١) — القيمةُ هي التسمية المخزَّنة فتُطابَق الصفوفُ الموروثة كما هي --}}
            @foreach (\App\Support\Platform\IssueState::MAP as $s)<option @selected($st === $s)>{{ $s }}</option>@endforeach
        </select>
        <label class="vh" for="fk">تصفية بالنوع</label>
        <select class="inp" id="fk" name="k" data-submit-on-change>
            <option value="">كل الأنواع</option>
            @foreach (['php' => 'PHP', 'api' => 'API', 'js' => 'متصفح', 'slow' => 'بطيء'] as $kk => $kl)<option value="{{ $kk }}" @selected($k === $kk)>{{ $kl }}</option>@endforeach
        </select>
        @if ($taxonomy)
            <label class="vh" for="fcat">تصفية بالصنف</label>
            <select class="inp" id="fcat" name="cat" data-submit-on-change>
                <option value="">كل الأصناف</option>
                @foreach (\App\Support\Ops\ErrorTaxonomy::CATEGORIES as $c)<option value="{{ $c }}" @selected($cat === $c)>{{ \App\Support\Ops\ErrorTaxonomy::LABELS[$c] ?? $c }}</option>@endforeach
            </select>
            <label class="vh" for="fsev">تصفية بالشدّة</label>
            <select class="inp" id="fsev" name="sev" data-submit-on-change>
                <option value="">كل الشدّات</option>
                @foreach (\App\Support\Ops\ErrorTaxonomy::SEVERITIES as $sv)<option value="{{ $sv }}" @selected($sev === $sv)>{{ \App\Support\Ops\ErrorTaxonomy::LABELS[$sv] ?? $sv }}@if (isset($bySeverity[$sv])) ({{ $bySeverity[$sv] }})@endif</option>@endforeach
            </select>
        @endif
        <label class="vh" for="fsort">الترتيب</label>
        <select class="inp" id="fsort" name="sort" data-submit-on-change>
            <option value="last_seen" @selected($sort === 'last_seen')>الأحدث ظهوراً</option>
            <option value="count" @selected($sort === 'count')>الأكثر تكراراً</option>
        </select>
        <button class="btn sm">تصفية</button>
        @if ($q !== '' || $st !== '' || $k !== '' || $cat !== '' || $sev !== '')<a class="btn ghost sm" href="{{ route('errors.index') }}">مسح</a>@endif
</form>

{{-- كلُّ بصمةٍ عطلٌ واحد: عدّادُه، ونصُّه كاملاً بموضعه، ونبضُ أسبوعيه، وزرُّ حالته --}}
<ol class="tc-faults">
    @forelse ($rows as $e)
        @php
            $stLbl = \App\Support\Platform\IssueState::label($e->status);
            $done = in_array($stLbl, ['محلول', 'متجاهَل'], true);
            $sp = $sparks[$e->id] ?? null; $spMax = $sp ? max(1, max($sp)) : 1;
        @endphp
        <li class="{{ $done ? 't-g done' : ($taxonomy && $e->severity ? ($sevT[$e->severity] ?? 't-g') : ($e->kind === 'slow' ? 't-wn' : 't-bad')) }}">
            <div class="cnt"><b>{{ number_format($e->count) }}</b><small>مرة</small></div>
            <div class="what">
                <p>
                    @if ($taxonomy && $e->severity)<span class="tc-lamp">{{ \App\Support\Ops\ErrorTaxonomy::LABELS[$e->severity] ?? $e->severity }}</span><span>{{ \App\Support\Ops\ErrorTaxonomy::LABELS[$e->category] ?? $e->category }}</span>@endif
                    <span>{{ $kindL[$e->kind] ?? $e->kind }}</span>
                    @if ($taxonomy && (int) $e->users > 1)<span>{{ $e->users }} متأثراً</span>@endif
                </p>
                <a href="{{ route('errors.show', $e->id) }}">{{ \Illuminate\Support\Str::limit($e->message, 200) }}</a>
                <p class="at"><bdi class="mono ltr">{{ $e->file ? str_replace(base_path() . '/', '', $e->file) . ($e->line ? ':' . $e->line : '') : '— بلا موضع —' }}</bdi></p>
                <p class="by">
                    @if ($e->url)<bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($e->url, 70) }}</bdi>@endif
                    @if ($e->user_id)<span>{{ $users[$e->user_id] ?? '؟' }}</span>@endif
                    <span>أول ظهور {{ $e->first_seen?->diffForHumans() }}</span>
                </p>
            </div>
            <div class="beat">
                <span>آخر ظهور {{ $e->last_seen->diffForHumans() }}</span>
                @if ($sp)
                    <div class="spark" role="img" aria-label="{{ array_sum($sp) }} وقوعاً معيَّناً خلال ١٤ يوماً">@foreach ($sp as $v)<i class="{{ $v ? 'on' : '' }}" style="--v:{{ (int) round($v * 100 / $spMax) }}%"></i>@endforeach</div>
                    <small>١٤ يوماً</small>
                @else
                    <small>بلا عيّنات خلال ١٤ يوماً</small>
                @endif
            </div>
            <div class="do">
                <span class="bdg {{ $stLbl === 'محلول' ? 'ok' : ($stLbl === 'جديد' ? 'bad' : ($stLbl === 'متجاهَل' ? 'g' : 'wn')) }}">{{ $stLbl }}</span>
                @foreach (['قيد المعالجة', 'محلول'] as $to)
                    @continue($to === $e->status)
                    <form class="inline" method="POST" action="{{ route('errors.status', $e->id) }}">
                        @csrf<input type="hidden" name="to" value="{{ $to }}"><button class="btn ghost xs">{{ $to }}</button>
                    </form>
                @endforeach
            </div>
        </li>
    @empty
        <li class="nil">@include('partials.empty', ['icon' => '🎉', 'text' => 'لا أخطاء مسجلة — النظام نظيف'])</li>
    @endforelse
</ol>
{{ $rows->links('partials.pagination') }}
@endsection
