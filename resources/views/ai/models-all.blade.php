@extends('layouts.app')
@section('title', 'نماذج الذكاء الاصطناعي')
@section('content')

{{-- ═══ النماذجُ عبر المزوّدين (المرحلة ٢ · W8 · §١١) ═══
     شاشةُ المزوّدِ الواحدِ تخدم الدورة؛ وهذه تخدم السؤالَ العرضيّ: «أيُّ
     نموذجٍ عندي يقرأ صورةً وبأيِّ كلفة؟» — ولا يُجاب بفتحِ خمسِ شاشات. --}}

<div class="tk-top"><h2>النماذج</h2><p>{{ $models->count() }} على الرفّ، و«غيرُ معروفة» ليست «غيرُ مدعومة»</p></div>

@include('ai._sections')

{{-- ═══ الترشيح — قائمةٌ بيضاءُ لا مُدخلٌ حرّ ═══ --}}
<form method="GET" action="{{ route('ai.models.all') }}" class="ai-sift">
    <select class="inp" name="provider" aria-label="المزوّد">
        <option value="">كلُّ المزوّدين</option>
        @foreach ($providers as $p)
            <option value="{{ $p->id }}" @selected($provider === (string) $p->id)>{{ $p->label }}</option>
        @endforeach
    </select>
    <select class="inp" name="cap" aria-label="القدرة">
        <option value="">أيُّ قدرة</option>
        @foreach ($capabilities as $c)
            <option value="{{ $c }}" @selected($cap === $c)>{{ $c }}</option>
        @endforeach
    </select>
    <select class="inp" name="state" aria-label="الحالة">
        <option value="">أيُّ حالة</option>
        <option value="enabled"  @selected($state === 'enabled')>مُفعَّل</option>
        <option value="disabled" @selected($state === 'disabled')>مُعطَّل</option>
        <option value="gone"     @selected($state === 'gone')>أُزيل من المنبع</option>
    </select>
    <button class="btn p sm">🔎 رشِّح</button>
    @if ($cap || $state || $provider)
        <a class="btn ghost sm" href="{{ route('ai.models.all') }}">مسحُ الترشيح</a>
    @endif
</form>
@if ($cap !== '')
    <p class="tk-hint">الترشيحُ بالقدرةِ يُظهر <b>المُثبَتَ وحدَه</b>: نموذجٌ قدرتُه «غيرُ معروفة» لا يُعَدّ داعماً لها — <b>والمجهولُ لا يمرّ عند التنفيذ</b>.</p>
@endif

{{-- رفٌّ لكلِّ مزوّد، والنموذجُ علبةٌ عليه: قدراتُه على وجهها وسعرُه على بطاقتها --}}
@forelse ($models->groupBy(fn ($m) => $m->provider?->label ?? '—') as $shelf => $row)
<section class="ct-shelf {{ 'h-' . (\App\Support\Platform\Modules\Face::hue($shelf)) }}">
    <h3>{{ $shelf }} <small>{{ count($row) }}</small></h3>
    <div>
    @foreach ($row as $m)
        @php($ctx = ((array) $m->limits)['context_window'] ?? null)
        @php($in = ((array) $m->pricing)['input_per_1k'] ?? null)
        <article class="{{ $m->enabled ? 'on' : '' }}">
            <span class="ct-st">{{ $m->enabled ? 'مُفعَّل' : 'مُعطَّل' }}</span>
            <b class="mono ltr">{{ $m->litellm_model_name }}</b>
            @if (mb_strtoupper((string) $m->health) === 'UNAVAILABLE')<span class="bdg wn">أُزيل من المنبع</span>@endif
            <p>@foreach ((array) $m->capabilities as $k => $fact)
                @continue (! is_array($fact) || ($fact['v'] ?? null) !== true)
                <span>{{ $k }}</span>
            @endforeach</p>
            <dl>
                <div><dt>نافذة</dt><dd>@if (is_array($ctx) && ($ctx['v'] ?? null) !== null)<span class="mono ltr">{{ number_format((int) $ctx['v']) }}</span>@else غيرُ معروفة @endif</dd></div>
                <div><dt>سعرٌ تقديريّ</dt><dd>@if (is_array($in) && is_numeric($in['v'] ?? null))<span class="mono ltr" title="تقديريّ">{{ rtrim(rtrim(number_format((float) $in['v'], 6), '0'), '.') }} USD/1k</span>@else سعرٌ غيرُ معروف @endif</dd></div>
            </dl>
            @if ($m->provider)
                <a class="btn ghost sm" href="{{ route('ai.models.index', $m->provider) }}">{{ $manage ? '⚙️ تهيئة' : '👁️ تفصيل' }}</a>
            @endif
        </article>
    @endforeach
    </div>
</section>
@empty
    <div class="empty">
        <b>{{ ($cap || $state || $provider) ? 'لا نموذجَ يطابق الترشيح.' : 'لا نموذجَ مُسجَّلٌ بعد.' }}</b>
        <div class="sub">
            @if ($cap || $state || $provider)
                وسّع الترشيحَ — أو أثبِت القدرةَ بفاحصِ المستوى E إن كانت «غيرَ معروفة».
            @else
                ابدأ من مزوّدٍ واكتشف نماذجَه، ثمّ اخترها وفعّلها.
            @endif
        </div>
        <a class="btn p sm" href="{{ route('ai.providers.index') }}">🔌 إلى المزوّدين</a>
    </div>
@endforelse

@endsection
