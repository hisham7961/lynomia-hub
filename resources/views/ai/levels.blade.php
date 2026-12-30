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

<div class="tblwrap"><table class="tbl"><thead><tr><th>الدرجة</th><th>ما فيها</th><th>ميزات أدنى ما تحمله هذه الدرجة</th></tr></thead><tbody>
@foreach ($LV::LABELS as $k => $l)
    <tr><td><b>{{ $l }}</b></td><td>{{ $LV::MEANS[$k] }}</td>
        <td>{{ implode('، ', array_filter($S::FEATURES, fn ($f) => $S::feature($f) === $k, ARRAY_FILTER_USE_KEY)) ?: 'لا شيء' }}</td></tr>
@endforeach
</tbody></table></div>

<div class="ai-form">
    <h3>حقول كل وحدة</h3>
    <p class="tk-hint">حقل يضيفه المدير بنفسه مقيد دائماً. وما يقرؤه «اسأل Hub» تُحسب درجته من الحقول التي حملها فعلاً، لا من الوحدة.</p>
    @foreach ($modules as $m)
        <details class="tk-more"><summary>{{ $m['label'] }}</summary>
            @foreach ($LV::LABELS as $k => $l)
                @if ($m['in'][$k] !== [])<p><b>{{ $l }}:</b> {{ implode('، ', $m['in'][$k]) }}</p>@endif
            @endforeach
        </details>
    @endforeach
</div>
@endsection
