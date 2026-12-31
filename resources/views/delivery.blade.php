@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'مسار التسليم')
@section('content')
<div class="hero">
    <div>
        <h2>🛤️ مسار التسليم</h2>
        <div class="sub">من <b>الطلب</b> إلى <b>الميزة</b> إلى <b>الإصدار</b>.</div>
    </div>
    <a class="btn ghost sm" href="{{ route('delivery', ['fresh' => 1]) }}">↻ تحديث</a>
</div>

{{-- زمن التسليم: السؤال الذي يُسأل ولا يُجاب — كم يستغرق الطلب حتى يصل المستخدم؟ --}}
@if ($lead)
@php $lm = max(1, $lead['worst']); $lp = fn ($v) => round($v / $lm * 100, 1); @endphp
<section class="pe-track">
    <header><b>{{ $lead['median'] }}</b><div><h3>يوماً، وسيط زمن التسليم</h3><p>من الطلب حتى يصل المستخدم</p></div></header>
    <div class="line" aria-hidden="true"><i style="--v:{{ $lp($lead['best']) }}%"></i><i class="md" style="--v:{{ $lp($lead['median']) }}%"></i><i style="--v:{{ $lp($lead['avg']) }}%"></i><i style="--v:100%"></i></div>
    <dl><div><dt>أسرع تسليم</dt><dd>{{ $lead['best'] }} يوم</dd></div>
        {{-- العيّنةُ تُعلَن: رقمٌ جزئيّ يُقرأ كأنه الكلُّ كذبة --}}
        <div><dt>المتوسط ({{ $lead['n'] }} ميزة{{ ($lead['sampled'] ?? false) ? ' — آخر ' . ($lead['sampleLimit'] ?? 300) . ' منشورة' : '' }})</dt><dd>{{ $lead['avg'] }} يوم</dd></div>
        <div><dt>أبطأ تسليم</dt><dd class="{{ $lead['worst'] > 90 ? 'txt-bad' : '' }}">{{ $lead['worst'] }} يوم</dd></div></dl>
    @if (count($lead['slowest']))
        <ol>@foreach ($lead['slowest'] as $s)<li style="--v:{{ $lp($s['days']) }}%"><a href="{{ route('m.show', ['feats', $s['id']]) }}">{{ \Illuminate\Support\Str::limit($s['title'], 60) }}</a><i aria-hidden="true"></i><b class="{{ $s['days'] > 90 ? 'txt-bad' : '' }}">{{ $s['days'] }} يوم</b></li>@endforeach</ol>
    @endif
</section>
@endif

{{-- إيقاع الإصدار والتصاميم --}}
<div class="grid2 pe-acct">
    @if ($cadence)
    <div class="card kid">
        <h3>🚀 إيقاع الإصدار <span class="bdg {{ $cadence['tone'] }}">{{ $cadence['n30'] }} هذا الشهر</span></h3>
        <div class="sub" style="margin-bottom:8px">{{ $cadence['verdict'] }}</div>
        <table class="mini">
            <tr><td>نشرات إنتاجية (٩٠ يوماً)</td><td class="acts mono">{{ $cadence['n90'] }}</td></tr>
            <tr><td>فشل أو تراجع</td>
                <td class="acts mono {{ $cadence['failPct'] > 10 ? 'txt-bad' : '' }}">
                    {{ $cadence['failPct'] === null ? FieldMask::TEXT : $cadence['failN'] . ' · ' . $cadence['failPct'] . '٪' }}</td></tr>
            @if ($cadence['avgMin'] !== null)
                <tr><td>متوسط مدة النشر</td><td class="acts mono">{{ $cadence['avgMin'] }} دقيقة</td></tr>
            @endif
        </table>
    </div>
    @endif

    @if ($designs)
    <div class="card kid">
        <h3>🎨 التصاميم <span class="bdg {{ $designs['late'] ? 'bad' : '' }}">{{ $designs['open'] }} مفتوح</span></h3>
        <table class="mini">
            <tr><td>متأخرة عن موعدها</td><td class="acts mono {{ $designs['late'] ? 'txt-bad' : '' }}">{{ $designs['late'] ?? FieldMask::TEXT }}</td></tr>
            <tr><td>بانتظار مراجعة</td><td class="acts mono">{{ $designs['waiting'] }}</td></tr>
            <tr><td>في دورة تعديلات</td><td class="acts mono">{{ $designs['revising'] }}</td></tr>
            <tr><td>بلا مُسنَد إليه</td><td class="acts mono {{ $designs['unassigned'] ? 'txt-bad' : '' }}">{{ $designs['unassigned'] ?? FieldMask::TEXT }}</td></tr>
        </table>
        <div class="sub" style="margin-top:6px;font-size:12px">
            تصميمٌ بلا مُسنَدٍ إليه ليس «في الطابور» — هو خارج الطابور.
        </div>
    </div>
    @endif
</div>

{{-- أين ينكسر الخيط --}}
<section class="pe-snap">
    <h3 class="cardtitle">🧵 أين ينكسر الخيط <span class="bdg {{ collect($breaks)->where('tone','bad')->count() ? 'bad' : '' }}">{{ count($breaks) }}</span></h3>
    @forelse ($breaks as $b)
        <div class="brk">
            <span class="ic">{{ $b['icon'] }}</span>
            <div >
                <a href="{{ route('m.show', [$b['module'], $b['id']]) }}"><b>{{ \Illuminate\Support\Str::limit($b['title'], 70) }}</b></a>
                <div class="sub">
                    <span class="bdg {{ $b['tone'] }}">{{ $b['kind'] }}</span> {{ $b['why'] }}
                </div>
            </div>
        </div>
    @empty
        @unless ($unseen)<div class="empty" style="padding:24px 12px"><span class="big">🧵</span>
            الخيط متّصل: كل طلبٍ مقبولٍ له أثر، وكل ميزةٍ منشورةٍ لها نشرٌ يوثّقها.</div>@endunless
    @endforelse
    @if ($unseen)<p class="sub">فحوصٌ محجوبة عن دورك، فلا يُقال هنا إنها سليمة: {{ implode('، ', $unseen) }}.</p>@endif
</section>

{{-- خطّ الإصدارات: ماذا في كل إصدار، وكم بينه وبين سابقه --}}
@if (count($releases))
<section class="pe-rel">
    <h3 class="cardtitle">📜 خطّ الإصدارات — ماذا في كل واحد</h3>
    @foreach ($releases as $r)
        <div class="rel">
            <div class="relhead">
                <a href="{{ route('m.show', ['deploys', $r['id']]) }}"><b class="mono">{{ $r['ver'] }}</b></a>
                @if ($r['prev'])<span class="sub mono">← {{ $r['prev'] }}</span>@endif
                @if ($r['app'])<span class="bdg">{{ $r['app'] }}</span>@endif
                @if ($r['status'])<span class="bdg {{ hub_tone($r['status']) }}">{{ $r['status'] }}</span>@endif
                <span class="spacer" style="flex:1"></span>
                <span class="sub mono">
                    {{ $r['at'] ? \Illuminate\Support\Carbon::parse($r['at'])->format('Y-m-d') : FieldMask::text('deploys', 'deployedAt', '—') }}
                    @if ($r['gap'] !== null) · بعد {{ $r['gap'] }} يوماً @endif
                    @if ($r['by']) · {{ $r['by'] }} @endif
                </span>
            </div>
            @if (count($r['lines']))
                <ul class="rellist">
                    @foreach ($r['lines'] as $l)<li>{{ \Illuminate\Support\Str::limit($l, 130) }}</li>@endforeach
                </ul>
            @else
                <div class="sub">{{ FieldMask::hidden('deploys', 'changesLog') ? 'سجل التغييرات محجوب عن دورك.' : '— بلا سجل تغييرات: لا يُعرف ما فيه إن وجب التراجع.' }}</div>
            @endif
        </div>
    @endforeach
</section>
@endif

@endsection
