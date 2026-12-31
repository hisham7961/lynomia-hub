@extends('layouts.app')
@section('title', 'نظرة التحكّم')
@section('content')
{{-- نظرةُ التحكّم (WP-10.1/10.2 · spec §32 · §33 · §12).
     **مفترقُ طرقٍ لا لوحةٌ عملاقة**: ستُّ بطاقاتٍ قارئةٍ فقط تحيل إلى مراكزها،
     وتحتها صفُّ «يستدعي تدخّلك». لا تفصيلَ يُكرَّر هنا، ولا رقمَ يُحسب هنا —
     وكلُّ ما لا يقيسه محرّكُه يُكتب «—» لا صفراً. --}}
@php
    use App\Support\Insights\AttentionQueue;
    $ccOrder = ['security', 'operations', 'errors', 'audit', 'quality', 'execution'];
    $ccShown = collect($ccOrder)->map(fn ($k) => $cards[$k] ?? null)
        ->filter(fn ($c) => $c && ! empty($c['visible']))->values();
    $ccSevTone = ['حرج' => 'bad', 'مهم' => 'wn', 'اطّلاع' => 'i'];
    // العدّادُ **من الصفّ المعروض** لا من الصفّ الكامل: شارةٌ تقول «٧ مهمّة» فوق
    // قائمةٍ فيها اثنتان تُفقد الرقمَ معناه — والصفُّ هنا مُصفّىً بحكم التصميم.
    $ccCount = fn (string $sev) => count(array_filter($queue, fn ($s) => ($s['sev'] ?? '') === $sev));
@endphp

@component('partials.pagehead', ['icon' => '🎛️', 'title' => 'نظرة التحكّم', 'crumb' => 'النظام',
    'sub' => 'ستُّ بطاقاتٍ تقول أين تقف، وصفٌّ واحدٌ يقول بمَ تبدأ — والتفصيلُ في مركزه لا هنا.'])
    <a class="btn ghost sm" href="{{ route('recs') }}">💡 مركز التوصيات ←</a>
    <a class="btn ghost sm" href="{{ request()->url() . '?' . http_build_query(collect(request()->query())->filter(fn ($v) => ! is_array($v))->all() + ['fresh' => 1]) }}">🔄 أعد الحساب</a>
@endcomponent

{{-- ═══ البطاقاتُ الستّ ═══ كلُّ بطاقةٍ رابطٌ إلى مركزها، وقيمتُها من قارئه --}}
<div class="au-six">@include('partials.cc.kpis', ['items' => $ccShown->map(fn ($c) => [
    'label' => $c['icon'] . ' ' . $c['label'],
    'value' => $c['value'],
    'tone'  => $c['tone'] ?? '',
    'sub'   => $c['sub'] ?? '',
    'url'   => $c['url'] ?? null,
    'hint'  => $c['hint'] ?? null,
])->all()])</div>

<div class="se-foot">@include('partials.cc.freshness', ['at' => $at, 'ttl' => $ttl])</div>

@if ($ccShown->count() < 6)
    <div class="se-foot">
        بطاقاتٌ محجوبةٌ عنك: مراكزُ التشغيل والأخطاء للمالك، والتدقيقُ لحاملِ رايته — ولا تُحسَب أصلاً لمن لا يراها.
    </div>
@endif

{{-- ═══ صفُّ «يستدعي تدخّلك» (WP-10.2 · §33) ═══
     إشاراتُ النظام كلُّها والحرجُ وحدَه من التجاريّ. **قراءةٌ هنا وتصرّفٌ هناك**:
     الإقرارُ والتأجيل سكّةٌ واحدةٌ في مركز التوصيات (recs.act) — فلا سطحَ فعلٍ ثانٍ. --}}
<section class="se-sec">
    <header><h3>يستدعي تدخّلك</h3>
        <p>@if ($ccCount('حرج') > 0)<b class="bad">{{ $ccCount('حرج') }}</b> حرج @endif @if ($ccCount('مهم') > 0)<b>{{ $ccCount('مهم') }}</b> مهم @endif @if ($ccCount('اطّلاع') > 0)<b>{{ $ccCount('اطّلاع') }}</b> للاطّلاع@endif</p></header>
    {{-- (§29) قائمةٌ مُعلَنةٌ للتقنيات المساعدة بـrole لأن CSS يُسقط دلالتها --}}
    <ol class="au-tri" role="list" aria-label="بنودُ التدخّل">
    @forelse ($queue as $it)
        <li role="listitem" class="{{ $ccSevTone[$it['sev']] ?? '' }}">
            <div><b>{{ $it['title'] }}</b>
                <p>{{ $it['why'] }}</p>
                @if (! empty($it['fix']))<p class="se-do"><b>التوصية:</b> {{ $it['fix'] }}</p>@endif
                @include('partials._also', ['also' => $it['also'] ?? []])
                {{-- «رُصد» و«المسؤول» يُكتبان إن وُجدا فقط: نموذجُ الصحّة لقطةٌ بلا
                     ذاكرةِ «منذ متى»، والتنبيهُ لا يُسنَد إلى شخص — و«الآن» أو
                     مسؤولٌ مفترَضٌ في مكان الغياب كذبٌ صغير يُبنى عليه قرار. --}}
                <small>@if (! empty($it['detected']))رُصد <span title="{{ $it['detected'] }}">{{ \Illuminate\Support\Carbon::parse($it['detected'])->diffForHumans() }}</span>@else لا تاريخَ رصدٍ محفوظ@endif @if (! empty($it['owner'])) · المسؤول: {{ $it['owner'] }}@endif · <bdi class="mono ltr">{{ $it['key'] }}</bdi></small></div>
            <span class="au-sev">{{ $it['sev'] }}@if (! empty($it['type']))<small>{{ AttentionQueue::TYPE_LABELS[$it['type']] ?? $it['type'] }}</small>@endif @if (($it['state'] ?? 'open') === 'ack')<small>مُقَرّة</small>@endif</span>
            <a class="btn {{ $it['sev'] === 'حرج' ? 'p' : '' }} sm" href="{{ $it['url'] }}">{{ $it['action'] ?? 'افتح' }} ←</a>
        </li>
    @empty
        <li class="se-calm">@if ($masked)لا شيءَ يستدعي تدخّلك الآن فيما يظهر لك.@else لا شيءَ يستدعي تدخّلك الآن — لا نتيجةَ أمنٍ حرجة، ولا مكوّنَ نظامٍ ساقطاً، ولا عطلاً حرجاً مفتوحاً، ولا سلسلةَ تدقيقٍ مكسورة، ولا نقصَ جودةٍ حرجاً، ولا هدفاً حرجاً متأخّراً.@endif

            <small>وغيابُ الإشارة ليس شهادةَ سلامة: بطاقةٌ تقول «—» أعلاه تعني قياساً لم يبدأ.</small></li>
    @endforelse
    </ol>
    @if ($masked)<p class="se-foot">تنبيهات لا تظهر لك لأن أصلها محجوب عن دورك: {{ implode('، ', $masked) }}.</p>@endif
    <p class="se-foot">إشاراتُ النظام كلُّها، والحرجُ وحدَه من إشارات العمل. وما دون ذلك والإقرارُ والتأجيلُ في <a href="{{ route('recs') }}">مركز التوصيات</a>.</p>
</section>

<details class="ax-hid"><summary>من أين يأتي كلُّ رقمٍ هنا؟</summary>
    <div class="sub">
        <b>الأمن</b> من <bdi class="mono ltr">SecurityPosture::summary</bdi> و<bdi class="mono ltr">SecurityFindings::openCounts</bdi> ·
        <b>التشغيل</b> من <bdi class="mono ltr">Health::check</bdi> (الحالةُ نفسُها التي يقرؤها <bdi class="mono ltr">/healthz</bdi>) والحوادثُ المفتوحة ·
        <b>الأخطاء</b> من <bdi class="mono ltr">ErrorStats::cards</bdi> ·
        <b>التدقيق</b> من آخر صفٍّ في تاريخ التحقّق، وعند غيابه من ذيل السلسلة — <b>ولا فحصَ سلسلةٍ كاملاً في طلب</b> ·
        <b>الجودة</b> من <bdi class="mono ltr">DataQuality::scan</bdi> ·
        <b>التنفيذ</b> من <bdi class="mono ltr">ExecutionStats::executionSummary</bdi>.<br>
        لا رقمَ يُحسب في هذه الصفحة، ولا رقمَ مركّبٌ يجمعها: من يقرأ درجةً مركّبةً لا يعرف ما الذي يُصلحه ليرفعها.
        والصفحةُ مخبّأةٌ {{ $ttl }} ثانية لأن فحصَ الصحّة وحدَه عشراتُ الاستعلامات — و«آخرُ حساب» مكتوبٌ أعلاه لا مُخفى.
    </div>
</details>
@endsection
