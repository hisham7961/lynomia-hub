@extends('layouts.app')
@section('title', 'درجات الحساسية')
@section('content')

{{-- ما في كلِّ درجة (C-013). يُقرأ من config/ai_sensitivity.php نفسِه، فما هنا هو ما يُنفَّذ --}}
@php($LV = \App\Support\Ai\Privacy\Classification::class)
@php($S = \App\Support\Ai\Privacy\Sensitivity::class)

<div class="tk-top"><h2>درجات الحساسية</h2><p>ما الذي يجوز أن يخرج من Hub إلى كل مزوّد ذكاء</p>
    <a class="btn ghost sm" href="{{ route('ai.providers.index') }}">🔌 المزوّدون</a></div>

@include('ai._sections')

<div class="tk-note">لكل مزوّد سقف. ما درجته فوق السقف لا يُرسَل إليه، ويُستعمل مزوّد آخر في السلسلة إن وُجد، وإلا قيل السبب لمن طلب.
    ورؤية الناس للبيانات في Hub لا تتغير بهذا.</div>

<div class="ai-form">
<h3>ما في كل درجة</h3>
<div class="tblwrap"><table class="tbl"><thead><tr><th>الدرجة</th><th>ما فيها</th><th>ميزات أدنى ما تحمله هذه الدرجة</th></tr></thead><tbody>
@foreach ($LV::LABELS as $k => $l)
    <tr><td><b>{{ $l }}</b></td><td>{{ $LV::MEANS[$k] }}</td>
        <td>{{ implode('، ', array_filter($S::FEATURES, fn ($f) => $S::feature($f) === $k, ARRAY_FILTER_USE_KEY)) ?: 'لا شيء' }}</td></tr>
@endforeach
</tbody></table></div>
</div>

{{-- الرموزُ بدل الأسماء (C-014) --}}
@php($M = \App\Support\Ai\Privacy\Minimiser::class)
<div class="ai-form" id="names">
    <h3>إخفاء الأسماء عن المزوّد</h3>
    <p class="tk-hint">قبل أن يخرج الطلب يوضع رمز مكان ما تختاره، ويعود الأصل في الجواب. يسري على كل مزوّد وكل ميزة، ومنها نتائج الأدوات والملفات.</p>
    @if ($manage)
        <form method="POST" action="{{ route('ai.names') }}">@csrf
            <fieldset class="wf-set"><legend class="vh">ما يُخفى</legend>
                @foreach ($M::LEVELS as $k => $l)
                    <label><input type="radio" name="hide" value="{{ $k }}" @checked($M::level() === $k)> {{ $l }} <small class="mut">{{ $M::HIDES[$k] }}</small></label>
                @endforeach
            </fieldset>
            @error('hide')<div class="ferr">{{ $message }}</div>@enderror
            <button class="btn p">احفظ</button>
        </form>
    @else
        <p><b>{{ $M::LEVELS[$M::level()] }}</b></p>
    @endif
    <p class="tk-hint">اسم لا سجل له في Hub يخرج كما كُتب، وكذلك الاسم الأول وحده. ولا يغيّر هذا سقف أي مزوّد. ومع إخفاء الأسماء لا يجد البحث بالمعنى أحداً باسمه، ويبقى البحث العادي.</p>
</div>

<div class="ai-form">
    <h3>حقول كل وحدة</h3>
    <p class="tk-hint">حقل يضيفه المدير بنفسه مقيد دائماً. وما يقرؤه «اسأل Hub» تُحسب درجته من الحقول التي حملها فعلاً، لا من الوحدة.</p>
    @foreach ($modules as $m)
        <details class="tk-more"><summary><span>{{ $m['label'] }}
            <small class="mut">@foreach (array_reverse($LV::LABELS) as $k => $l)@if ($m['in'][$k] !== []) {{ $l }}: {{ count($m['in'][$k]) }}.@endif @endforeach</small></span></summary>
            @foreach ($LV::LABELS as $k => $l)
                @if ($m['in'][$k] !== [])<p><b>{{ $l }}:</b> {{ implode('، ', $m['in'][$k]) }}</p>@endif
            @endforeach
        </details>
    @endforeach
</div>
@endsection
