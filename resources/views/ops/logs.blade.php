@extends('layouts.app')
@section('title', 'بحث السجلّ')
@section('content')
{{-- (WP-3.5 · critic #18) بحثُ السجلّ المحدود: ذيلُ الملفات المؤرَّخة (السائق daily —
     laravel-YYYY-MM-DD.log) بسقفِ بايتات، لا laravel.log الذي لا يوجد أبداً.
     كلُّ نصٍّ معروضٍ مرّ بالمُطهِّر الواحد في المتحكّم قبل وصوله هنا. --}}
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span><a href="{{ route('errors.index') }}">مركز الأخطاء والسجلات</a><span aria-hidden="true">‹</span><b>بحث السجلّ</b></nav>
        <h2>📜 بحث السجلّ المحدود</h2>
        <div class="sub">ذيلُ ملفات <bdi class="mono ltr">{{ $pattern }}</bdi> — بسقف {{ $capKb }} ك.ب للطلب، لا الملف كاملاً</div>
    </div>
    <a class="btn ghost sm" href="{{ route('ops.index') }}">🖥️ مركز التشغيل ←</a>
</div>

@include('partials.timerange', ['range' => $range])

<form class="tc-sift tc-sift5" method="GET">
        {{-- المدى الحاليّ يُحفظ كما هو (كبسولةً أو حدوداً مخصّصة) عند تطبيق المرشِّحات --}}
        @foreach ($range->toQuery() as $trK => $trV)<input type="hidden" name="{{ $trK }}" value="{{ $trV }}">@endforeach
        <label class="vh" for="lq">بحث</label>
        <input class="inp" id="lq" name="q" value="{{ $q }}" placeholder="🔎 ابحث في نص القيد">
        <label class="vh" for="llvl">المستوى</label>
        <select class="inp" id="llvl" name="level" data-submit-on-change>
            <option value="">كل المستويات</option>
            @foreach ($levels as $lv)<option @selected($level === $lv)>{{ $lv }}</option>@endforeach
        </select>
        <label class="vh" for="lrid">معرّف الطلب</label>
        <input class="inp ltr" id="lrid" name="rid" value="{{ $rid }}" placeholder="request_id">
        <label class="vh" for="lroute">المسار</label>
        <input class="inp ltr" id="lroute" name="route" value="{{ $routeF }}" placeholder="route">
        <button class="btn sm">تصفية</button>
        @if ($q !== '' || $level !== '' || $rid !== '' || $routeF !== '')<a class="btn ghost sm" href="{{ route('errors.logs') }}">مسح</a>@endif
</form>

<section class="tc-tape">
    <header>
        <h3>القيود المطابقة <b>{{ number_format($total) }}</b></h3>
        <p>
            @if (count($scanned))
                قُرئ {{ $readKb }} ك.ب من {{ count($scanned) }} {{ count($scanned) === 1 ? 'ملف' : 'ملفات' }}
                (@foreach ($scanned as $s)<bdi class="mono ltr">{{ $s['file'] }}</bdi>@if ($s['partial']) — ذيلُه فقط @endif @if (! $loop->last)· @endif @endforeach)
            @else
                لا ملفات ضمن المدى
            @endif
        </p>
        <table><thead><tr>@include('partials.cc.th', ['col' => 'at', 'label' => 'رتّب بالوقت', 'default' => 'at'])</tr></thead></table>
    </header>
    {{-- السقفُ معلَن لا موهِم بالكمال: ما جاوز الصفوفَ المعروضة موجودٌ في الملف لا هنا --}}
    @if ($total > $maxRows)
        <p class="cap">⚠️ طابق {{ number_format($total) }} قيداً — يُعرض أحدثُ {{ $maxRows }} فقط؛ ضيّق المدى أو المرشِّحات لما بعدها.</p>
    @endif
    @if (count($entries))
        <ol>
            @foreach ($entries as $e)
                <li class="{{ in_array($e['level'], ['CRITICAL', 'ALERT', 'EMERGENCY', 'ERROR'], true) ? 't-bad' : ($e['level'] === 'WARNING' ? 't-wn' : 't-g') }}">
                    <bdi class="mono ltr at">{{ $e['at'] }}</bdi><b class="mono ltr">{{ $e['level'] }}</b>
                    <div><bdi class="mono ltr">{{ $e['text'] }}</bdi>@if ($e['more'])<small>… و{{ $e['more'] }} سطرَ أثرٍ إضافيّاً في الملف</small>@endif</div>
                </li>
            @endforeach
        </ol>
    @else
        <p class="tc-none">{{ count($scanned)
            ? 'لا قيود مطابقة ضمن الذيل المقروء (' . $readKb . ' ك.ب) — جرّب توسيع المدى أو إزالة مرشِّح'
            : 'لا ملفات سجلّ مؤرَّخة ضمن هذا المدى (' . $pattern . ') — السجلّ يُكتب من مستوى ' . strtoupper((string) config('logging.channels.daily.level', 'warning')) . ' فما فوق، ويومٌ بلا تحذيرات يومٌ بلا ملف' }}</p>
    @endif
</section>
@endsection
