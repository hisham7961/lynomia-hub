@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'الأهداف والنتائج')
@section('content')
@php
    $srcLabels = hub_kr_sources();
    $num = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $hid = $b['hid'];
    $val = fn ($key, $v) => FieldMask::hidden('krs', $key) ? 'محجوب' : $num($v);
    $cnt = fn ($v) => $v ?? 'محجوب';
@endphp
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>اللوحات</span><span aria-hidden="true">‹</span><b>الأهداف والنتائج</b></nav>
        <h2>🎯 الأهداف والنتائج (OKR)</h2>
        <div class="sub">نسبٌ <b>محسوبة</b> من النتائج الرئيسية، ومقارنةٌ بالإيقاع المتوقَّع من الفترة.        </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        @if (hub_can(auth()->user(), 'okrs', 'e'))
            <form method="POST" action="{{ route('okrs.refresh') }}" class="inline">
                @csrf<button class="btn ghost sm">🔄 حدّث القيم الآلية</button>
            </form>
        @endif
        @if (app(\App\Support\Platform\InformationArchitecture::class)->guard('strategy', auth()->user()))<a class="btn sm" href="{{ route('strategy.index') }}">الخطة الاستراتيجية</a>@endif
        <a class="btn ghost sm" href="{{ route('m.index', 'okrs') }}">جدول الأهداف ←</a>
        <a class="btn ghost sm" href="{{ route('m.index', 'krs') }}">النتائج الرئيسية ←</a>
    </div>
</div>

{{-- عدّاداتُ الأعلام (WP-8.5 · §47) — كلٌّ منها **محسوبٌ من عمودٍ حقيقي** لا مكتوب --}}
<div class="pe-canopy">
    <div class="avg" style="--v:{{ min(100, max(0, (int) ($b['avg'] ?? 0))) }}%"><b>{{ $hid['pct'] ? 'محجوب' : ($b['avg'] !== null ? $b['avg'] . '٪' : '—') }}</b><span>متوسط الإنجاز المحسوب</span><i aria-hidden="true"></i><small>{{ $b['n'] }} هدفاً{{ $b['measured'] === null ? '' : '، ' . $b['measured'] . ' مقيساً' }}{{ $hid['link'] || FieldMask::hidden('krs', 'source') ? '' : '، ' . $b['auto'] . ' يقرأ قيمه آلياً' }}</small></div>
    <ul>
        <li class="{{ $b['behind'] ? 'bad' : '' }}"><b>{{ $cnt($b['behind']) }}</b>متأخر عن إيقاعه</li>
        <li class="ok"><b>{{ $cnt($b['ahead']) }}</b>متقدّم على إيقاعه</li>
        <li class="{{ $b['overdue'] ? 'bad' : '' }}"><b>{{ $cnt($b['overdue']) }}</b>فات موعدَه ولم يكتمل</li>
        <li class="{{ $b['blocked'] ? 'bad' : '' }}"><b>{{ $cnt($b['blocked']) }}</b>متعثّر (حالةٌ معلَنة)</li>
        <li class="{{ $b['stalled'] ? 'wn' : '' }}"><b>{{ $cnt($b['stalled']) }}</b>راكد — بلا قياسٍ منذ {{ $b['stallDays'] }} أيام</li>
        @if ($b['unmeasured'])<li class="bad"><b>{{ $b['unmeasured'] }}</b>بلا نتائج رئيسية — لا يُقاس</li>@endif
    </ul>
</div>

{{-- ما يحتاج نظرةً الآن + فعلُ المعالجة (§6.13): زرٌّ يفتح **مهمّةً** في نظام
     المهامّ القائم، بذاكرةٍ تمنع التكرار — لا جدولَ إجراءاتٍ تصحيحية ثانياً. --}}
@if (count($b['attention']))
    <section class="pe-flags"><h3>أهدافٌ تحتاج معالجة</h3>
        @foreach ($b['attention'] as $r)
            @php $o = $r['o']; @endphp
            <article><b>{{ $hid['pct'] ? 'محجوب' : ($r['pct'] === null ? '—' : $r['pct'] . '٪') }}</b>
                <div><a href="{{ route('m.show', ['okrs', $o->id]) }}">{{ FieldMask::title('okrs', $o) }}</a>
                    <small>{{ implode('، ', array_filter([$r['level'], $o->period, $r['owner'], $r['project']])) }}</small></div>
                <span>@if ($r['overdue'])<span class="bdg bad">فات موعدَه</span>@endif
                        @if ($r['blocked'])<span class="bdg bad">متعثّر</span>@endif
                        @if ($r['stalled'])<span class="bdg wn">راكد</span>@endif</span>
                <div>
                        @if (hub_monitor() && hub_can(auth()->user(), 'tasks', 'a'))
                            <form method="POST" action="{{ route('remediation.store') }}">@csrf
                                <input type="hidden" name="kind" value="okr">
                                <input type="hidden" name="ref" value="{{ $o->id }}">
                                <button class="btn ghost xs" title="تفتح مهمّةً واحدةً لهذا الهدف — والنقرة الثانية تُعيدك إليها">🛠 مهمّة معالجة</button>
                            </form>
                        @endif
                </div></article>
        @endforeach
    </section>
@endif

@forelse ($b['rows'] as $r)
    @php $o = $r['o']; $p = $r['p']; @endphp
    {{-- الجذعُ هدفٌ، والأغصانُ نتائجُه: طولُ كلِّ غصنٍ ما تحقّق منها --}}
    <article class="pe-tree {{ ($p['tone'] ?? '') === 'bad' ? 'bad' : '' }}">
        <div class="trunk">
            <small>{{ $hid['level'] ? 'المستوى محجوب' : ($o->level ?: '—') }}{{ $o->period ? '، ' . $o->period : '' }}</small>
            <h3><a href="{{ route('m.show', ['okrs', $o->id]) }}">{{ FieldMask::title('okrs', $o) }}</a></h3>
            <p class="pc"><b>{{ $hid['pct'] ? 'محجوب' : ($p && $p['pct'] !== null ? $p['pct'] . '٪' : '—') }}</b>@if ($p && ($p['pace'] ?? ''))<span class="bdg {{ $p['tone'] }}">{{ $p['pace'] }}</span>@endif</p>
 {{-- الشريطُ طولُه النسبةُ وعلامتُه المتوقَّع: من حُجب عنه أحدُهما لا يُرسم له --}}
            @if ($p && ! $hid['pct'] && ! $hid['pace'])
            <div class="pace" style="--v:{{ max(0, min(100, $p['pct'] ?? 0)) }}%;--t:{{ min(100, max(0, $p['expected'] ?? 0)) }}%" role="img" aria-label="المنجز {{ $p['pct'] ?? 0 }}٪@if (($p['expected'] ?? null) !== null)، والمتوقَّع {{ $p['expected'] }}٪@endif"><i></i>@if (($p['expected'] ?? null) !== null)<u title="المتوقَّع في هذا الوقت من الفترة: {{ $p['expected'] }}٪"></u>@endif</div>
            <p>@if (($p['expected'] ?? null) !== null)المتوقَّع الآن <b>{{ $p['expected'] }}٪</b>@if (($p['gap'] ?? null) !== null)، الفجوة <b class="{{ $p['gap'] < 0 ? 'txt-bad' : '' }}">{{ $p['gap'] > 0 ? '+' : '' }}{{ $p['gap'] }}</b>@endif
                @else لا فترة محدَّدة (البداية والاستحقاق) — فلا يُحسب الإيقاع @endif</p>
            @elseif ($p)
            <p>الإيقاع محجوب عن دورك</p>
            @endif
            @if ($p)
            <p>{{ $p['measured'] === null ? $p['count'] . ' نتيجة رئيسية' : $p['measured'] . '/' . $p['count'] . ' نتيجة مقيسة' }}{{ $p['autoCount'] ? '، ' . $p['autoCount'] . ' آلية' : '' }}</p>
            @endif
            <p class="foot">{{ ! empty($r['owner']) ? '👤 ' . $r['owner'] : '' }}{{ ! empty($r['project']) ? ' 🚀 ' . $r['project'] : '' }}
                @if ($o->due) ينتهي {{ substr((string) $o->due, 0, 10) }}
                    @if (($p['daysLeft'] ?? null) !== null)<span class="{{ $p['daysLeft'] < 0 ? 'txt-bad' : '' }}">({{ $p['daysLeft'] < 0 ? 'متأخر ' . abs($p['daysLeft']) . ' يوماً' : 'بقي ' . $p['daysLeft'] . ' يوماً' }})</span>@endif
                @endif</p>
        </div>

        @if ($hid['link'])
            <div class="bare">نتائجُ هذا الهدف محجوبة عن دورك.</div>
        @elseif (! $p)
            <div class="bare">
                ⚠️ <b>بلا نتائج رئيسية</b> — الهدف بلا KR لا يُقاس، وأي نسبةٍ عليه ادّعاء.
                @if (hub_can(auth()->user(), 'krs', 'a'))
                    <a href="{{ route('m.create', 'krs') }}">أضف نتيجةً رئيسية</a> بقيمة بدايةٍ وهدف.
                @else
                    اطلب ممّن يملك إضافةَ النتائج الرئيسية أن يضيف واحدةً بقيمة بدايةٍ وهدف.
                @endif
            </div>
        @else
            <ol class="limbs">
                @foreach ($p['krs'] as $kr)
                    <li class="{{ $kr['pct'] === null ? 'nil' : '' }}" style="--v:{{ min(100, max(0, (float) ($kr['pct'] ?? 0))) }}%">
                        <div class="top"><a href="{{ route('m.show', ['krs', $kr['id']]) }}">{{ $kr['title'] }}</a>
                            @if ($kr['weight'] !== null && $kr['weight'] != 1)<span class="bdg g">وزن {{ $num($kr['weight']) }}</span>@endif
                            <b>{{ $hid['kr'] ? 'النسبة محجوبة' : ($kr['pct'] === null ? 'بلا هدفٍ أو قيمة' : $kr['pct'] . '٪') }}</b></div>
                        <i aria-hidden="true"></i>
                        <div class="ends"><span>من {{ $val('startValue', $kr['start']) }}</span><span>الآن <b>{{ $val('currentValue', $kr['current']) }}</b></span><span>إلى {{ $val('targetValue', $kr['target']) }} {{ $kr['unit'] }}</span>
                            @if ($kr['auto'] === null)
                            @elseif ($kr['auto'])<span class="src">🤖 {{ $srcLabels[$kr['source']] ?? $kr['source'] }}، {{ $kr['readAt'] ? 'قُرئت ' . \Illuminate\Support\Carbon::parse($kr['readAt'])->diffForHumans() : 'لم تُقرأ بعد' }}</span>
                            @else<span class="src">✍️ يدوي</span>@endif</div>
                    </li>
                @endforeach
            </ol>
        @endif
    </article>
@empty
    <div class="card"><div class="empty"><span class="big">🎯</span>
        لا أهداف بعد —
        @if (hub_can(auth()->user(), 'okrs', 'a'))
            <a href="{{ route('m.create', 'okrs') }}">ابدأ بهدفٍ واحد</a> ثم أضف له نتائج رئيسية قابلة للقياس.
        @else
            اطلب ممّن يملك إضافةَ الأهداف أن يبدأ بهدفٍ واحد ثم نتائجَ رئيسية قابلة للقياس.
        @endif
    </div></div>
@endforelse

<details class="pe-how"><summary>كيف تُحسب هذه الأرقام؟</summary><p>
        <b>تقدّم النتيجة</b> = (الحالية − البداية) ÷ (الهدف − البداية)، ويقبل الاتجاه النازل (هدفٌ أقل من البداية).<br>
        <b>تقدّم الهدف</b> = متوسط نتائجه <b>موزوناً</b> بأوزانها — ويُكتب على الهدف تلقائياً فتبقى القوائم صادقة.<br>
        <b>المتوقَّع</b> = ما مضى من الفترة (البداية ← الاستحقاق). و<b>الإيقاع</b>: فجوةٌ فوق ‎+١٠ «متقدّم»،
        وفوق ‎−٥ «على المسار»، ودونها «متأخر» — الهامش لأن التقلّب اليومي ليس تعثّراً.<br>
        <b>المصدر الآلي</b> يغلب أي كتابةٍ يدوية على النتيجة — وإلا فما فائدة الأتمتة إن نقضتها آخر لمسةِ يد.
    </p></details>
@endsection
