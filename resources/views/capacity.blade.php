@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'القدرات والاستغلال')
@section('content')
@php
    $t = $c['totals'];
    // رقمٌ حُجب أصلُه عن القارئ يُكتب محجوباً لا صفراً
    $see = $c['sees'];
    $num = fn (string $k, int $d = 0) => $see[$k] ? number_format($t[$k] ?? 0, $d) : FieldMask::TEXT;
@endphp
<div class="hero">
    <div>
        <h2>📊 القدرات والموارد</h2>
        <div class="sub">هل يستطيع فريقك تنفيذ ما التزمتَ به؟</div>
    </div>
    <form class="filters" method="GET">
        <input type="hidden" name="p" value="{{ request()->query('p') }}">
        <label class="vh" for="cf">من تاريخ</label>
        <input class="inp" id="cf" type="date" name="from" value="{{ $c['from'] }}">
        <label class="vh" for="ct">إلى تاريخ</label>
        <input class="inp" id="ct" type="date" name="to" value="{{ $c['to'] }}">
        <button class="btn sm">عرض</button>
    </form>
</div>

@include('partials.lens', ['lensModules' => ['tasks', 'hr', 'leaves', 'attend']])

{{-- الكيانُ المختار لا يُصفّي هذه اللوحة (الجولة ٣ · V7): `hub_capacity` محرّكٌ
     على مستوى المنشأة كلِّها، فكان يقول «٣١ موظّفاً و٥٬٢٣١ ساعةً متاحة» تحت كيانٍ
     بلا موظّفٍ واحد بينما «فريقي اليوم» يقول ٠ من الجدول نفسِه. حتى تُصفّى فعلاً،
     تُقال الحقيقةُ فوق الأرقام مباشرةً — لا في حاشية. --}}
@include('partials._groupnums', [
    'what' => 'ساعاتُ الفريق وجدولُ الأحمال أدناه',
    'parts' => 'كلُّ أرقام هذه اللوحة (المتاح · المحجوز · المسجَّل · الاختناقات · جدول الموظفين)'])

@php $cMax = max(100, ...array_map(fn ($r) => (float) ($r['load'] ?? 0), $c['rows'] ?: [['load' => 100]])); $cOne = 100 / $cMax * 100; $tLoad = ($t['available'] ?? 0) > 0 ? ($t['booked'] ?? 0) / $t['available'] * 100 : null; @endphp
{{-- طاقةُ الفريق خزّاناً واحداً: المتاحُ وعاؤه، والمحجوزُ ما مُلئ، والمسجَّلُ علامةٌ عليه --}}
<section class="pe-tank">
    <div class="tank" style="--v:{{ min(100, round($tLoad ?? 0)) }}%;--l:{{ min(100, ($t['available'] ?? 0) > 0 ? round(($t['logged'] ?? 0) / $t['available'] * 100) : 0) }}%" role="img" aria-label="المحجوز {{ ! $see['load'] ? FieldMask::TEXT : ($tLoad === null ? '—' : round($tLoad) . '٪') }} من المتاح"><i></i><u></u></div>
    <dl>
        <div><dd>{{ $num('available') }}</dd><dt>ساعة متاحة للفريق</dt></div>
        <div class="bk"><dd>{{ $num('booked', 1) }}</dd><dt>ساعة محجوزة بمهام مفتوحة</dt></div>
        <div class="lg"><dd>{{ $num('logged', 1) }}</dd><dt>ساعة مسجَّلة فعلياً</dt></div>
        <div><dd>{{ $c['workDays'] }}</dd><dt>يوم عمل × {{ $c['hoursDay'] }} ساعات</dt></div>
        <div class="{{ ($t['over'] ?? 0) ? 'bad' : '' }}"><dd>{{ $see['load'] ? ($t['over'] ?? 0) : FieldMask::TEXT }}</dd><dt>فوق طاقتهم (اختناق)</dt></div>
        <div><dd>{{ $see['load'] ? ($t['idle'] ?? 0) : FieldMask::TEXT }}</dd><dt>طاقة متاحة دون النصف</dt></div>
    </dl>
</section>

<section class="pe-beams" style="--one:{{ round($cOne, 2) }}%">
    @if (count($c['rows']))<header aria-hidden="true"><span></span><div><b>طاقته كاملة</b></div><span></span></header>@endif
    @forelse ($c['rows'] as $r)
        <article class="{{ ($r['load'] ?? 0) > 100 ? 'over' : (($r['load'] ?? 0) > 85 ? 'near' : '') }} {{ $r['linked'] ? '' : 'loose' }}">
            <div class="who">
                {{-- الرابطُ لمن يفتحه وحدَه (L5-03): المحجوبُ اسمُه لا `id` له فلا رابط --}}
                @if (! empty($r['id']))<a href="{{ route('m.show', ['hr', $r['id']]) }}">{{ $r['name'] }}</a>@else<b>{{ $r['name'] }}</b>@endif
                <small>{{ $see['dept'] ? ($r['dept'] ?: 'بلا قسم') : 'القسم ' . FieldMask::TEXT }}@if ($r['leaveDays'])، {{ $r['leaveDays'] }} يوم إجازة@elseif (! $see['available'])، إجازاته {{ FieldMask::TEXT }}@endif</small></div>
            <div class="beam" role="img" aria-label="الحمل {{ ! $see['load'] ? FieldMask::TEXT : ($r['load'] === null ? 'غير محسوب' : $r['load'] . '٪') . '، محجوز ' . $r['booked'] . ' من ' . $r['available'] . ' ساعة' }}">
                @if ($r['linked'])<i style="width:{{ round(min(100, $r['load'] ?? 0) * $cOne / 100, 2) }}%"></i>@if (($r['load'] ?? 0) > 100)<em style="width:{{ round(($r['load'] - 100) * $cOne / 100, 2) }}%"></em>@endif
                <b>{{ ! $see['load'] ? FieldMask::TEXT : ($r['load'] === null ? '—' : $r['load'] . '٪') }}</b>
                @else<span>بلا حساب مستخدم مربوط — لا تُحتسب مهامه</span>@endif</div>
            <dl><div><dt>محجوز / متاح</dt><dd>{{ $r['booked'] ?? 'محجوب' }} / {{ $r['available'] ?? 'محجوب' }}</dd></div>
                <div><dt>مسجَّل</dt><dd>{{ $r['logged'] ?? 'محجوب' }}</dd></div>
                <div><dt>الاستغلال</dt><dd class="{{ $r['util'] === null ? '' : ($r['util'] >= 70 ? 'ok' : ($r['util'] >= 40 ? 'wn' : '')) }}">{{ ! $see['util'] ? 'محجوب' : ($r['util'] !== null ? $r['util'] . '٪' : '—') }}</dd></div>
                <div><dt>مهام</dt><dd>{{ $r['tasks'] ?? 'محجوب' }}</dd></div><div><dt>مشاريع</dt><dd>{{ $r['projects'] ?? 'محجوب' }}</dd></div></dl>
        </article>
    @empty
        <div class="empty"><span class="big">👥</span>لا موظفين على رأس العمل</div>
    @endforelse
</section>

<details class="pe-how"><summary>كيف تقرأ هذه الأرقام؟</summary>
    <p><b>المتاح</b> = (أيام العمل − الإجازات المعتمدة) × ساعات اليوم، و<b>المحجوز</b> = الساعات المقدَّرة لمهامه المفتوحة المستحقة في الفترة.<br>
        <b>الحمل</b> يخبرك بالالتزام القادم: فوق ١٠٠٪ يعني وعدتَ بأكثر مما يملك الموظف من ساعات — إما تؤجّل أو توزّع أو توظّف.<br>
        <b>الاستغلال</b> يخبرك بالماضي: كم من ساعاته المتاحة سُجّلت فعلاً. الفجوة بين الاثنين غالباً تعني تقديرات غير واقعية أو ساعات لا تُسجَّل.<br>
        ⚠️ موظف بلا حساب مستخدم مربوط لا تُحتسب مهامه — اربطه من ملفه الوظيفي ليظهر حمله الحقيقي.<br>
        عطلة الأسبوع الجمعة والسبت (تُضبط بالإعداد <span class="mono ltr">cost.weekend</span>)، وساعات اليوم بـ<span class="mono ltr">cost.work_hours</span>.
    </p></details>
@endsection
