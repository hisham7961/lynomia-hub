@extends('layouts.app')
@section('title', 'ميزانيّات الذكاء')
@section('content')

{{-- ═══ الميزانيّاتُ — حجزٌ قبل الإنفاقِ لا حسابٌ بعدَه ═══

     ميزانيّةٌ تُفحَص **بعد** الإنفاقِ ليست ميزانيّة. ولذلك يُحجَز التقديرُ قبل
     النداء، ويُلتزَم بالفعليِّ بعدَه، ويُفرَج عمّا لم يقع. --}}

@php($fmt = fn ($micro) => $micro === null ? '—' : number_format($micro / \App\Support\Ai\Governance\AiCost::SCALE, 4))

<div class="tk-top"><h2>ميزانيّاتُ الذكاءِ وحصصُه</h2><p>حجزٌ قبل النداء، والتزامٌ بعدَه</p></div>

@include('ai._sections')

@if ($budgets->isEmpty())
    <div class="empty">
        <b>لا ميزانيّةَ معرَّفة.</b>
        <div class="sub">ولا سقفَ إذاً — الإنفاقُ محكومٌ بحرّاسِ الطلبِ الواحدِ وحدَها
        (سقفُ رموزِ المخرَج وعددُ النداءات). أضِف ميزانيّةً أدناه.</div>
    </div>
@else
<div class="bg-tanks">
    @foreach ($budgets as $b)
        @php($s = $status[(string) $b->id] ?? null)
        @php($pct = $s['pct'] ?? null)
        @php($res = $b->limit_micro ? min(100, (int) round(($s['reserved_micro'] ?? 0) * 100 / $b->limit_micro)) : 0)
        <article class="{{ $b->enabled ? '' : 'off' }} {{ ($pct ?? 0) >= 90 ? 'h-coral' : (($pct ?? 0) >= 70 ? 'h-amber' : 'h-teal') }}">
            {{-- مؤشّرُ الوقود: المملوءُ ما بقي، والمخطَّطُ ما حُجز ولم يُنفَق بعد --}}
            <div class="bg-dial {{ $pct === null ? 'none' : '' }}" style="--used:{{ min(100, (int) ($pct ?? 0)) }};--res:{{ $res }}">
                <b>@if (($s['available_micro'] ?? null) === null)∞@else<span class="mono ltr">{{ $fmt($s['available_micro']) }}</span>@endif</b>
                <span>{{ ($s['available_micro'] ?? null) === null ? 'بلا سقفِ مال' : 'المتبقّي' }}</span>
                @if ($pct !== null)<small>{{ $pct }}٪ مُستهلَك</small>@endif
            </div>
            <h3>{{ $b->label }} <small class="mono ltr">{{ $b->key }}</small></h3>
            <p><span class="bdg">{{ \App\Support\Ai\Governance\AiBudgets::SCOPE_WORDS[$b->scope_type] ?? $b->scope_type }}</span> @if (isset($offices[$b->scope_id])){{ $offices[$b->scope_id] }}@elseif ($b->scope_id && $b->scope_type !== 'global')<span class="mono ltr">{{ $b->scope_id }}</span>@endif {{ $b->period }} <span class="mono ltr">{{ $s['period_key'] ?? '—' }}</span>
                {!! $b->enabled ? '<span class="bdg ok">فاعلة</span>' : '<span class="bdg">مُعطَّلة</span>' !!}
                @if (! $b->enforce)<span class="bdg wn">تراقب ولا تمنع</span>@endif</p>
            <dl>
                <div><dt>السقف</dt><dd>
                    @if ($b->limit_micro !== null)<span class="mono ltr">{{ $fmt($b->limit_micro) }}</span> {{ $b->currency }}@endif
                    @if ($b->limit_requests)<small>≤ {{ $b->limit_requests }} طلب</small>@endif
                    @if ($b->limit_tokens)<small>≤ {{ $b->limit_tokens }} رمزاً</small>@endif
                    @if ($b->limit_micro === null && ! $b->limit_requests && ! $b->limit_tokens)—@endif</dd></div>
                <div><dt>المُنفَق</dt><dd><span class="mono ltr">{{ $fmt($s['spent_micro'] ?? null) }}</span><small>{{ $s['requests'] ?? 0 }} طلباً · {{ $s['tokens'] ?? 0 }} رمزاً</small></dd></div>
                <div><dt>المحجوز</dt><dd><span class="mono ltr">{{ $fmt($s['reserved_micro'] ?? null) }}</span></dd></div>
                <div><dt>بلا كلفةٍ مُقاسة</dt><dd>@if (($s['unknown_cost_events'] ?? 0) > 0)<span class="bdg wn">{{ $s['unknown_cost_events'] }}</span>@else — @endif</dd></div>
            </dl>
            @if ($b->notes)<p class="tk-hint">{{ $b->notes }}</p>@endif
            @if ($canManage)
            <footer>
                <form method="POST" action="{{ route('ai.budgets.toggle', $b) }}">@csrf
                    <button class="btn ghost sm">{{ $b->enabled ? '⏸️ تعطيل' : '▶️ تفعيل' }}</button></form>
                <form method="POST" action="{{ route('ai.budgets.destroy', $b) }}"
                      data-confirm-native="إزالةُ الميزانيّة «{{ $b->label }}»؟">
                    @csrf @method('DELETE')
                    <button class="btn ghost sm danger">🗑️ إزالة</button></form>
            </footer>
            @endif
        </article>
    @endforeach
</div>
@endif

@if ($canManage)
<div class="ai-form">
    <h3>ميزانيّةٌ جديدة</h3>
    <div class="tk-hint">
        <b>ابدأ بـ«تراقب ولا تمنع»</b> واقرأ أسبوعاً قبل أن تفرض — فرقمٌ خُمِّن
        ثمّ فُرض يقطع عملاً قائماً بلا تفسير.
    </div>
    <form method="POST" action="{{ route('ai.budgets.store') }}">@csrf
        <div class="row">
            <label>المفتاح
                <input name="key" required pattern="[a-z0-9._-]+" class="mono ltr" placeholder="monthly-global"></label>
            <label>الاسم المعروض
                <input name="label" required maxlength="191" placeholder="السقفُ الشهريُّ العامّ"></label>
            <label>النطاق
                <select name="scope_type">
                    @foreach (\App\Support\Ai\Governance\AiBudgets::SCOPES as $sc)
                        <option value="{{ $sc }}" @selected(old('scope_type') === $sc)>{{ \App\Support\Ai\Governance\AiBudgets::SCOPE_WORDS[$sc] }}</option>
                    @endforeach
                </select></label>
            <label>معرّفُ النطاق
                <input name="scope_id" class="mono ltr" list="bd-offices" value="{{ old('scope_id') }}" placeholder="يُترَك فارغاً مع «كل الذكاء»"><datalist id="bd-offices">@foreach ($offices as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</datalist></label>
            <label>الفترة
                <select name="period">
                    @foreach (\App\Support\Ai\Governance\AiBudgets::PERIODS as $pr)
                        <option value="{{ $pr }}" @selected($pr === 'monthly')>{{ $pr }}</option>
                    @endforeach
                </select></label>
        </div>
        <div class="row">
            <label>سقفُ المال ({{ \App\Support\Ai\Governance\AiCost::CURRENCY }})
                <input name="limit_amount" type="number" step="0.0001" min="0" placeholder="بلا سقفِ مال"></label>
            <label>سقفُ الطلبات
                <input name="limit_requests" type="number" min="1" placeholder="بلا سقفِ عدد"></label>
            <label>سقفُ الرموز
                <input name="limit_tokens" type="number" min="1" placeholder="بلا سقفِ رموز"></label>
            <label class="row">
                <input type="hidden" name="enforce" value="0">
                <input type="checkbox" name="enforce" value="1"> افرضها (وإلّا فهي تراقب ولا تمنع)</label>
        </div>
        <label>ملاحظة
            <input name="notes" maxlength="1000" placeholder="سقفٌ تجريبيٌّ للربع الأوّل"></label>
        <div><button class="btn p">➕ أضِف الميزانيّة</button></div>
    </form>
</div>
@endif

<details class="tk-more"><summary>كيف تُحسب الميزانيّة؟</summary>
    <p><b>المالُ عددٌ صحيح:</b> يُخزَّن بالميكرو (١٫٠٠ = ١٬٠٠٠٬٠٠٠). والقرارُ يقع في القاعدةِ بجملةٍ شرطيّةٍ واحدة — <b>فطلبان متزامنان عند الحافّةِ لا يمرّان معاً</b>.</p>
    <p><b>مجهولٌ ≠ صفر:</b> كلفةٌ لا تُقدَّر <b>لا تمرّ تحت سقفِ مالٍ مفروض</b>، وتُعَدّ عدّاً مستقلّاً.</p>
    <p><b>مراقبةٌ قبل الفرض:</b> ميزانيّةٌ بلا فرضٍ تقيس ولا تمنع.</p>
    <p><b>الحجزُ ينقضي:</b> مسارٌ مات بين الحجزِ والالتزامِ يُفرَج عنه بعد {{ \App\Support\Ai\Governance\AiBudgets::RESERVATION_TTL_MIN }} دقيقة.</p>
</details>

@endsection
