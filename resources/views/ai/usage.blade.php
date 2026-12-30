@extends('layouts.app')
@section('title', 'استهلاك الذكاء الاصطناعي')
@section('content')

{{-- ═══ الاستهلاك — سجلُّ حوكمةٍ عندنا وفاتورةٌ عند البوّابة ═══

     قرارُ المرحلةِ ٢ («لا قياسَ مكرَّر») لم يُنقَض بل حُدَّ: ما نكتبه هنا ليس
     نسخةً ثانيةً من فاتورةِ المزوّد، بل **قرارُ الحوكمةِ ونسبتُه إلى صاحبِه**
     — وهو ما لا تعرفه البوّابةُ بحال، ولا تملك الحجزَ **قبل** الإنفاق أصلاً. --}}

<div class="tk-top"><h2>الاستهلاك والتكلفة</h2><p>آخرُ {{ $days }} يوماً، وكلُّ رقمٍ يقول من أين جاء</p>
    <nav class="fx-pick" aria-label="المدّة">@foreach ([7, 30, 90] as $d)<a class="{{ $days === $d ? 'on' : '' }}" @if ($days === $d) aria-current="page" @endif href="{{ route('ai.usage', ['days' => $d]) }}">{{ $d }} يوماً</a>@endforeach</nav>
</div>

@include('ai._sections')

@php($fmt = fn ($micro) => $micro === null ? '—' : number_format($micro / \App\Support\Ai\Governance\AiCost::SCALE, 4))

{{-- ═══ سجلُّ Hub — ما يعرفه عندنا، لا ما تعرفه البوّابة ═══
     وحدُّ الملكيّةِ صريح: البوّابةُ تملك **الكلفةَ المُبلَّغة**، وHub يملك
     **قرارَ الحوكمةِ ونسبتَه إلى صاحبِه**. ولا يخترع أحدُهما رقمَ الآخر. --}}
@php($sum = max(1, $ledger['events']))
<div class="us-top">
    <div class="us-cost"><b class="mono ltr">{{ $fmt($ledger['cost_micro']) }}</b> <span>{{ \App\Support\Ai\Governance\AiCost::CURRENCY }}</span>
        <p>@if ($ledger['cost_micro'] === null)<b>لا قياسَ بعد</b>: لم تمرّ محاولةٌ واحدة. <b>وهذا ليس «صفرَ إنفاق»</b>.@else مجموعُ ما <b>عُرفت</b> كلفتُه وحدَه.@endif</p></div>
    <div><b>{{ $ledger['events'] }}</b><p>محاولةٌ مُسجَّلة — منها {{ $ledger['ok'] }} ناجحةٌ و{{ $ledger['failed'] }} فاشلة</p></div>
    <div><b>{{ number_format($ledger['tokens']) }}</b><p>رمزاً في كلِّ المحاولات</p></div>
    <div class="{{ $ledger['unknown'] > 0 ? 'wn' : '' }}"><b>{{ $ledger['unknown'] }}</b><p>محاولةً <b>بلا كلفةٍ مُقاسة</b>، <b>المجهولُ ليس صفراً</b>.</p></div>
</div>

<section class="us-src">
    <h3>من أين جاء كلُّ رقم؟</h3>
    <div class="us-river" aria-hidden="true">@foreach (\App\Support\Ai\Governance\AiCost::SOURCES as $src)@if (($ledger['by_source'][$src]['n'] ?? 0) > 0)<i class="s{{ $loop->iteration }}" style="--w:{{ round($ledger['by_source'][$src]['n'] / $sum * 100, 1) }}%"></i>@endif @endforeach</div>
    <ul>
    @foreach (\App\Support\Ai\Governance\AiCost::SOURCES as $src)
        @php($row = $ledger['by_source'][$src] ?? ['n' => 0, 'cost' => 0])
        <li class="s{{ $loop->iteration }}"><b>{{ $src }}</b><span>{{ \App\Support\Ai\Governance\AiCost::label($src) }}</span><em>{{ $row['n'] }} محاولة</em>
            <em class="mono ltr">{{ $src === \App\Support\Ai\Governance\AiCost::UNKNOWN ? '—' : $fmt($row['cost']) }}</em></li>
    @endforeach
    </ul>
    <p class="tk-hint"><b>والأضعفُ يحكم المجموع.</b> فمجموعٌ فيه رقمٌ مجهولٌ ليس «مُبلَّغاً» مهما كثُر المُبلَّغُ فيه.</p>
    @if ($ledger['late'] + $ledger['waiting'] > 0)
    <p class="tk-hint" data-late-bills>نداءٌ لم تصل كلفتُه مع جوابه يُحسب بتقديره، ثم يُعدَّل فرقُه حين تُقرأ كلفتُه من سجلِّ إنفاق البوّابة.
        @if ($ledger['late'] > 0) عُدّل: <b>{{ \App\Support\Platform\Counted::of($ledger['late'], 'call') }}</b>. @endif
        @if ($ledger['waiting'] > 0) وينتظر: <b>{{ \App\Support\Platform\Counted::of($ledger['waiting'], 'call') }}</b>. @endif</p>
    @endif
</section>

@if ($ledger['by_model'] !== [])
@php($mTop = max(1, collect($ledger['by_model'])->max('tokens')))
<section class="us-flow">
    <h3>بالنموذج</h3>
    {{-- عرضُ التيّارِ بقدر الرموز التي عبرته --}}
    <ul>
    @foreach ($ledger['by_model'] as $row)
        <li style="--w:{{ max(3, round($row['tokens'] / $mTop * 100)) }}%"><b class="mono ltr">{{ $row['model'] }}</b><i aria-hidden="true"></i>
            <span>{{ number_format($row['tokens']) }} رمزاً في {{ $row['n'] }} محاولة</span><em class="mono ltr">{{ $fmt($row['cost']) }}</em>
            @if ($row['unknown'] > 0)<span class="bdg wn">{{ $row['unknown'] }} بلا كلفةٍ مُقاسة</span>@endif</li>
    @endforeach
    </ul>
</section>
@endif

@if ($ledger['by_failure'] !== [])
<section class="us-fail">
    <h3>الإخفاقاتُ بتصنيفِها</h3>
    <ul>
    @foreach ($ledger['by_failure'] as $row)
        <li><b>{{ $row['n'] }}</b><span><span class="mono ltr">{{ $row['failure'] }}</span><small>{{ \App\Support\Ai\Ask\AskFailures::message($row['failure']) }}</small></span></li>
    @endforeach
    </ul>
    <p class="tk-hint"><b>وليس كلُّ إخفاقٍ واحداً:</b> نفادُ رصيدٍ لا يُصلحه انتظارٌ، وحدُّ معدّلٍ ينقضي بمهلتِه، ومنعُ سياسةٍ قرارٌ لا عطل.</p>
</section>
@endif

@if (($ledger['turns'] ?? []) !== [])
<section class="us-turns">
    <h3>آخرُ الدورات — لكلِّ نداءٍ صفٌّ يُقرأ</h3>
    <details class="tk-more"><summary>ماذا تقول هذه الأعمدة؟</summary>
        <b>دورةٌ لا تُقرأ بعد وقوعِها تُخمَّن:</b> سببُ الانتهاءِ والسقفُ
        المُرسَلُ ورموزُ التفكيرِ هي ما يفرّق «بلغ الجوابُ سقفَه» من «أنفق
        النموذجُ السقفَ كلَّه تفكيراً» — <b>ولا نصَّ سؤالٍ ولا جوابٍ ولا
        وسائطَ أداةٍ هنا</b>.
    </details>
    <div class="tblwrap"><table class="tbl">
        <thead><tr>
            <th>الطلب</th><th>المحاولة</th><th>الحالة</th><th>الانتهاء</th>
            <th>الأداة</th><th>مدخل</th><th>مخرَج</th><th>تفكير</th>
            <th>السقف</th><th>ms</th>
        </tr></thead>
        <tbody>
        @foreach ($ledger['turns'] as $t)
            <tr>
                <td><span class="mono ltr">{{ $t['correlation'] }}</span></td>
                <td>{{ $t['attempt'] }}<span class="mut"> · {{ $t['relation'] }}</span></td>
                <td>
                    {{ $t['status'] }}
                    @if ($t['failure'])<br><span class="mono ltr mut">{{ $t['failure'] }}</span>@endif
                </td>
                <td><span class="mono ltr">{{ $t['finish'] ?? '—' }}</span></td>
                <td><span class="mono ltr">{{ $t['tool'] ?? '—' }}</span></td>
                <td>{{ $t['in']  ?? '—' }}</td>
                <td>{{ $t['out'] ?? '—' }}</td>
                {{-- **رموزُ تفكيرٍ تلتهم السقفَ تُوسَم** — فهي سببٌ لا رقمٌ عابر --}}
                <td class="{{ ($t['reasoning'] ?? 0) > 0 && $t['cap'] && $t['reasoning'] >= $t['cap'] * 0.8 ? 'wn' : '' }}">
                    {{ $t['reasoning'] ?? '—' }}
                </td>
                <td>{{ $t['cap'] ?? '—' }}</td>
                <td>{{ $t['ms'] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
</section>
@endif

<details class="tk-more"><summary>حدُّ الملكيّةِ صريح: من يملك أيَّ رقم؟</summary>
    <p>صفٌّ لكلِّ <b>محاولة</b> لا لكلِّ طلب: إعادةٌ واحتياطٌ يُريان محاولتين — <b>فمحاولةٌ أُنفقت تُرى</b>.</p>
    <p>الكلفةُ <b>المُبلَّغةُ</b> ملكُ البوّابةِ تُسجَّل كما وصلت ولا تُصحَّح، وHub يملك <b>قرارَ الحوكمةِ ونسبتَه إلى صاحبِه</b> — ولا يخترع أحدُهما رقمَ الآخر.</p>
    <p><b>ما يحقنه Hub عند البوّابة: {{ count($attribution) }} مفاتيحَ غيرِ شخصيّة</b> —
        @foreach ($attribution as $k)<span class="mono ltr">{{ $k }}</span>@if(! $loop->last) · @endif @endforeach —
        <b>مُلخَّصاتٌ لا معرّفات</b>، فلا اسمَ ولا بريدَ يبلغ خدمةً خارجيّة.</p>
</details>

@if (! $configured)
    <div class="empty">
        <b>البوّابةُ غيرُ مهيّأة.</b>
        <div class="sub">{{ $whyNot ?? 'لا عنوانَ ولا مفتاحَ إدارة' }} — ولا سجلَّ إنفاقٍ يُقرَأ قبل ضبطِها.</div>
        <div><a class="btn sm" href="{{ route('ai.settings') }}">⚙️ إلى الإعدادات</a></div>
    </div>
@else
    {{-- **القراءةُ بزرٍّ لا مع فتحِ الصفحة** — قاعدةُ المرحلةِ الأولى نفسُها --}}
    <div class="us-gate">
        <div>
            <div>
                <b>سجلُّ الإنفاقِ يُقرَأ من البوّابةِ عند الطلب</b>
                <div class="sub mut">صفحةٌ تتّصل عند كلِّ عرضٍ تصير بطيئةً لخدمةٍ متوقّفة.</div>
            </div>
            <a class="btn sm" href="{{ route('ai.usage', ['pull' => 1]) }}">🔄 اقرأ الآن</a>
        </div>
    </div>

    @if ($pulled)
        @if (($spend['ok'] ?? false) !== true)
            <div class="ai-form">
                <h3>تعذّرت القراءة</h3>
                <div class="sub">{{ $spend['error'] ?? 'لم تُجِب البوّابة' }}</div>
            </div>
        @else
            <div class="ai-form">
                <h3>الإنفاقُ بالنموذج <span class="mut">(تقديريّ · USD)</span></h3>
                @php($rows = is_array($spend['data'] ?? null) ? $spend['data'] : [])
                @forelse ($rows as $row)
                    @continue (! is_array($row))
                    <div class="us-line">
                        <b class="mono ltr">{{ $row['model'] ?? '—' }}</b>
                        <span class="mut">{{ $row['total_requests'] ?? $row['requests'] ?? '—' }} طلباً</span>
                        <span class="mono ltr">{{ isset($row['total_spend']) ? number_format((float) $row['total_spend'], 4) : '—' }} USD</span>
                    </div>
                @empty
                    <div class="empty">
                        <b>لا إنفاقَ مُسجَّلٌ بعد.</b>
                        <div class="sub">لم يمرّ طلبٌ عبر البوّابةِ حتّى الآن.</div>
                    </div>
                @endforelse
            </div>
        @endif

        @if (($activity['ok'] ?? false) === true)
            <div class="ai-form">
                <h3>نشاطُ الطلبات</h3>
                @php($ar = is_array($activity['data'] ?? null) ? $activity['data'] : [])
                @if ($ar === [])
                    <div class="empty"><b>لا نشاطَ مُسجَّل.</b></div>
                @else
                    <div class="sub mut">{{ count($ar) }} مدخلاً من سجلِّ نشاطِ البوّابة.</div>
                @endif
            </div>
        @endif
    @endif
@endif

@endsection
