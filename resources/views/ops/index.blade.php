@extends('layouts.app')
@section('title', 'مركز التشغيل')
@section('content')
@php $fmt = fn ($b) => \App\Support\Ops\SysMonitor::bytes($b === null ? null : (int) $b); @endphp
@php /* (WP-2.1) قُسّمت الشاشةُ أقساماً — كلُّ قسمٍ ملفُّه في ops/parts فتحرّر كلُّ حزمةِ عملٍ لاحقةٍ قسمَها وحده بلا تزاحم. البطاقاتُ داخل .kids تُضمَّن بمسافةٍ بادئةٍ تعوّض اقتطاعَ محرّكِ العرض (ltrim) لبادئة أول سطر. */ @endphp
@include('ops.parts.header')

@php
    // الغرفةُ التي جاء منها الطلب: فرزُ المجدولات صيانة، ومدى الزمن وفرزُ المسارات أداء
    $opsSort = (string) request()->query('sort', '');
    $opsRoom = in_array($opsSort, ['at', 'ms', 'fails'], true) || session('migrate_out') ? 'care' : ($opsSort !== '' || request()->query('page') || request()->query('range') || request()->query('from') ? 'perf' : 'now');
    $opsRooms = ['now' => ['الآن', 'الخدمات والخادم ونبض اليوم'], 'perf' => ['الأداء', 'المسارات ومن يستهلك'], 'deps' => ['الاعتماديات', 'التوافر وأثر النشر'], 'care' => ['الصيانة', 'الطوابير والمجدولات والنسخ']];
@endphp
<div data-tc-set="{{ $opsRoom }}">
<nav class="tc-rooms" aria-label="غرف مركز التشغيل">@foreach ($opsRooms as $rk => [$rn, $rs])<a href="#ops-{{ $rk }}" data-tc-pick="{{ $rk }}"><b>{{ $rn }}</b><small>{{ $rs }}</small></a>@endforeach</nav>
<section data-tc-panel="now" id="ops-now">

{{-- نموذجُ الصحّة الواحد: الحالةُ لكل مكوّنٍ حرج — هي نفسُها التي يقرؤها /healthz --}}
@include('ops.parts.health')

{{-- المؤشرات الحيّة: نِسبٌ لها معنى — «الحمل ٢٫٤» بلا عدد أنوية لا يقول شيئاً --}}
@include('ops.parts.system')

{{-- نبض ٢٤ ساعة: الشكل الزمني يفرّق بين حملٍ معتاد وقفزةٍ مفاجئة --}}
@include('ops.parts.pulse')

</section>
<section data-tc-panel="perf" id="ops-perf">
{{-- (WP-2.4) أداء المسارات والانحدار: مجمَّعةً في القاعدة، وhist لصفوف الصفحة وحدها --}}
@include('ops.parts.routes')

{{-- (WP-2.5) أهداف مستوى الخدمة وميزانية الخطأ — مطفأة كلياً ما لم تُضبط مفاتيح slo.* --}}
@include('ops.parts.slo')

{{-- من يستهلك: الرقم بلا فاعلٍ لا يُعالَج --}}
@include('ops.parts.consumers')

</section>
<section data-tc-panel="deps" id="ops-deps">
{{-- (WP-2.6) الاعتماديات من الإعداد الفعليّ + تاريخ التوافر مجمَّعاً في القاعدة --}}
@include('ops.parts.dependencies')

{{-- (WP-2.7) ارتباطُ الإصدار: النشراتُ مقابل أخطاء ما قبلها وما بعدها بحدٍّ أدنى للعيّنة --}}
@include('ops.parts.releases')

</section>
<section data-tc-panel="care" id="ops-care">
<h3 class="secttl">🛠️ التشغيل والصيانة</h3>

<div class="tc-care">
    @include('ops.parts.outbox')

    @include('ops.parts.scheduler')

    @include('ops.parts.backups')

    @include('ops.parts.errors')

    @include('ops.parts.db')

    @include('ops.parts.cache')

    @include('ops.parts.starters')

    {{-- فاحصان كانا يُرشَد إليهما بسطرِ طرفيةٍ لا يملكها صاحبُ استضافةٍ مشتركة،
         فلا يُشغَّلان أبداً: سلسلةٌ مختومةٌ لا يفحصها شيء، وانحرافُ مخطّطٍ لا يُكشف --}}
    @include('ops.parts.integrity')

    @include('ops.parts.env')

    @include('ops.parts.logtail')

    @include('ops.parts.demo')
</div>
</section>
</div>
<script src="{{ asset('js/pages-tech.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
