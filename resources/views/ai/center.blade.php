@extends('layouts.app')
@section('title', 'مركز الذكاء الاصطناعي')
@section('content')

{{-- ═══ نظرة — القسمُ الأوّلُ (المرحلة ٢ · W8 · §١١) ═══
     تجيب عن سؤالٍ واحد: **أيعمل؟ وإن لم يعمل فما الخطوةُ التالية؟**
     ولذلك ليست لوحةَ أرقامٍ تُزيّن. --}}

@php
    $ladder = [
        'NOT_CONFIGURED' => ['', 'غيرُ مُهيَّأ'],
        'DISABLED'       => ['wn', 'مُطفأ'],
        'READY'          => ['wn', 'جاهزٌ ولم يُختبر توليدٌ بعد'],
        'ENABLED'        => ['ok', 'يعمل — وتوليدٌ فعليٌّ تحقّق'],
        'PAUSED'         => ['wn', 'توقّف الإرسالُ مؤقّتاً'],
        'CEILING'        => ['wn', 'البوّابةُ تعمل، والسقفُ يردّ الأسئلة'],
        'DEVELOPMENT'    => ['wn', 'قيدَ التطوير'],
        'UNKNOWN'        => ['wn', 'غيرُ معلوم'],
    ];
    [$tone, $word] = $ladder[$snap['status']] ?? ['wn', $snap['status']];
    $sev = ['blocker' => ['', '⛔'], 'warn' => ['wn', '⚠️'], 'info' => ['', 'ℹ️']];
@endphp

<div class="tk-top"><h2>مركز الذكاء الاصطناعي</h2><p>حالةُ كلِّ حلقةٍ كما هي لا كما نتمنّاها</p></div>

@include('ai._sections')

{{-- ═══ سلّمُ الجاهزيّة — من سجلِّ القدراتِ لا سلّمٌ ثانٍ ═══ --}}
@php $of = fn ($x, $y) => $y ? round($x * 100 / $y) : 0; $cn = $snap['counts']; @endphp
<div class="ai-state {{ $tone === 'ok' ? 'on' : '' }}">
    <div><i aria-hidden="true"></i><h3>{{ $word }}</h3><p>{{ $snap['reason'] }}</p>
    {{-- ═══ الخطوةُ التاليةُ الواحدة — لا «لا توجد بيانات» ═══ --}}
    @if ($snap['next'] !== null)
        <div class="ai-next"><span>الخطوةُ التالية</span><b>{{ $snap['next']['title'] }}</b>
            @if ($snap['next']['route'])<a class="btn p" href="{{ route($snap['next']['route']) }}">اذهب →</a>@endif</div>
    @endif
    </div>
    <ul>
        <li style="--w:{{ $of($cn['providers_enabled'], $cn['providers']) }}%"><b>{{ $cn['providers_enabled'] }} / {{ $cn['providers'] }}</b> مزوّداً مُشغَّلاً <small>ومنها {{ $cn['providers_verified'] }} اعتماداً مُتحقَّقاً.</small></li>
        <li style="--w:{{ $of($cn['models_enabled'], $cn['models']) }}%"><b>{{ $cn['models_enabled'] }} / {{ $cn['models'] }}</b> نموذجاً مُفعَّلاً <small>والاستيرادُ لا يُفعِّل.</small></li>
        <li style="--w:{{ $of($cn['profiles_ready'], $cn['profiles']) }}%"><b>{{ $cn['profiles_ready'] }} / {{ $cn['profiles'] }}</b> غرضاً جاهزاً <small>الجاهزُ ما في سلسلته نموذجٌ صالح.</small></li>
    </ul>
</div>

{{-- ═══ مسارُ قبولِ الإنتاج — ثماني درجاتٍ **حالتُها مقروءةٌ لا مُؤشَّرة** ═══
     والخطوةُ التاليةُ أعلاه تقول «ما الآن»، وهذا يقول **«كم بقي»**. --}}
<section class="ai-road">
    <h3>مسارُ التشغيلِ الحقيقيّ</h3>
    <ol>
        @foreach ($path as $stepRow)
            <li class="{{ $stepRow['done'] ? 'done' : '' }}"><i aria-hidden="true">{{ $stepRow['done'] ? '✓' : $loop->iteration }}</i>
                @if ($stepRow['route'] && ! $stepRow['done'])<a href="{{ route($stepRow['route']) }}">{{ $stepRow['title'] }}</a>
                @else<span>{{ $stepRow['title'] }}</span>@endif
                <small class="mono ltr">{{ $stepRow['key'] }}</small><span class="vh">{{ $stepRow['done'] ? 'تمّت' : 'باقية' }}</span></li>
        @endforeach
    </ol>
</section>

{{-- ═══ الإعدادُ السريع (§٩) — يظهر ما دام في الأغراض فراغٌ يُملأ أو لا ميزانيّة ═══ --}}
@if (! empty($quick) && (collect($quick['profiles'])->contains('state', 'fill') || $quick['budget']))
    <section class="ai-quick" data-ai-quick>
        <h3>⚡ الإعدادُ السريع</h3>
        <div class="tk-hint">يملأ الأغراضَ <b>الفارغةَ وحدَها</b> من نماذج البوّابة — وما ضبطتَه لا يُمسّ. مفاتيحُ المزوّدين تبقى من «المزوّدون».</div>
        <ul>
            @foreach ($quick['profiles'] as $p)
                <li>
                    @if ($p['state'] === 'fill') ＋ <b>{{ $p['label'] }}</b>: {{ implode(' ← ', $p['models']) }}
                    @elseif ($p['state'] === 'configured') ✔ {{ $p['label'] }}: مضبوط
                    @else ✖ {{ $p['label'] }}: {{ $p['why'] }}
                    @endif
                </li>
            @endforeach
        </ul>
        <form method="POST" action="{{ route('ai.quick_setup') }}">@csrf
            @if ($quick['budget'])
                <label>سقفٌ شهريٌّ عامّ (USD) <input class="inp" type="number" name="usd" min="0" value="{{ $quick['budget']['usd'] }}"></label>
                <span class="sub">ولكلِّ غرضٍ {{ \App\Support\Ai\Center\AiQuickSetup::PURPOSE_MONTHLY_PCT }}٪ منه شهريّاً و{{ \App\Support\Ai\Center\AiQuickSetup::PURPOSE_DAILY_PCT }}٪ يوميّاً</span>
            @else
                <input type="hidden" name="usd" value="0">
            @endif
            @if ($quick['brain'])
                <label><input type="checkbox" name="brain" value="1"> فعّل البحثَ بالمعنى (نصوصُ السجلّات تُرسَل إلى مزوّد التضمين)</label>
            @endif
            <button class="btn p">⚡ طبّق</button>
        </form>
    </section>
@endif

{{-- ═══ يحتاج انتباهاً — مرتَّباً بالشدّةِ لا بالزمن ═══ --}}
<section class="ai-att">
    <h3>يحتاج انتباهاً <span class="mut">({{ count($snap['attention']) }})</span></h3>

    @forelse ($snap['attention'] as $a)
        @php([$tone2, $icon] = $sev[$a['severity']] ?? ['wn', '•'])
        <div class="ai-attr {{ $a['severity'] === 'blocker' ? 'stop' : '' }}">
            <span class="bdg {{ $tone2 }}">{{ $icon }}
                {{ $a['severity'] === 'blocker' ? 'مانع' : ($a['severity'] === 'warn' ? 'تحذير' : 'معلومة') }}</span>
            <div>
                <b>{{ $a['title'] }}</b>
                <div class="sub mut">{{ $a['why'] }}</div>
            </div>
            @if ($a['route'])
                <a class="btn p sm" href="{{ route($a['route']) }}">أصلِح</a>
            @endif
        </div>
    @empty
        <div class="tk-hint">
            <b>لا شيءَ يحتاج انتباهاً الآن.</b>
            <div class="sub">البوّابةُ والمزوّدون والنماذجُ والأغراضُ في حالٍ متّسق.</div>
        </div>
    @endforelse
</section>

@endsection
