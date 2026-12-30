@extends('layouts.app')
@section('title', 'لوحة الدعم')
@section('content')
<div class="tk-top"><h2>لوحة الدعم</h2><p>كلُّ تذكرةٍ في سباقٍ مع مهلتَيها</p>
    @if (hub_can(auth()->user(), 'tickets', 'a'))
        <a class="btn p sm" href="{{ route('m.create', 'tickets') }}">＋ تذكرة</a>
    @endif
</div>

<div class="sp-top">
    <div class="sp-now {{ $kpi['respLate'] + $kpi['resLate'] ? 'late' : '' }}">
        <b>{{ $kpi['open'] }}</b><span>تذاكر مفتوحة</span>
        <p><b class="{{ $kpi['respLate'] ? 'on' : '' }}">{{ $kpi['respLate'] }}</b> تجاوزت مهلة الاستجابة</p>
        <p><b class="{{ $kpi['resLate'] ? 'on' : '' }}">{{ $kpi['resLate'] }}</b> تجاوزت مهلة الحل</p>
    </div>
    <dl class="sp-pace">
        <div><dt>أول رد</dt><dd>{{ $kpi['avgResp'] !== null ? $kpi['avgResp'] . ' س' : '—' }}</dd><dd>متوسط أول رد (٣٠ يوماً)</dd></div>
        <div><dt>الحل</dt><dd>{{ $kpi['avgRes'] !== null ? $kpi['avgRes'] . ' س' : '—' }}</dd><dd>متوسط الحل (٣٠ يوماً)</dd></div>
        <div><dt>الالتزام</dt><dd class="{{ ($kpi['slaPct'] ?? 100) < 80 ? 'txt-bad' : '' }}">{{ $kpi['slaPct'] !== null ? $kpi['slaPct'] . '٪' : '—' }}</dd><dd>التزام SLA ({{ $kpi['done30'] }} مغلقة)</dd></div>
    </dl>
</div>

@php
    // كم مضى من المهلة: من لحظة الفتح إلى موعدها — والمتأخّرُ ممتلئ
    $used = fn ($from, $due) => $due ? max(3, min(100, (int) round($from->diffInMinutes(now(), true) * 100 / max(1, $from->diffInMinutes($due, true))))) : 0;
@endphp
<div class="sp-race">
@forelse ($queue as $t)
    @php $s = $t->sla; @endphp
    <article class="{{ $s['resLate'] || ($s['respPending'] && $s['respLate']) ? 'late' : '' }}">
        <div class="sp-who">
            <a href="{{ route('m.show', ['tickets', $t->id]) }}">{{ \Illuminate\Support\Str::limit($t->subject, 60) }}</a>
            <small>{{ \Illuminate\Support\Str::limit($t->customer, 24) ?: '—' }}، {{ $t->channel }}{{ $t->ext_id ? ' #' . $t->ext_id : '' }}</small>
            <small>{{ $t->priority ? $t->priority . '، ' : '' }}SLA: {{ $s['policy'] }}، فُتحت {{ $t->created_at->diffForHumans() }}</small>
        </div>
        <div class="sp-track {{ $s['respLate'] ? 'bad' : ($s['respPending'] ? '' : 'ok') }}">
            <span>الاستجابة</span><i style="--w:{{ $s['respPending'] ? $used($t->created_at, $s['respDue']) : 100 }}%"></i>
            <b>@if (! $s['respPending']){{ $s['respLate'] ? 'رُدّ متأخراً' : '✓ رُدّ في الوقت' }}
                @elseif ($s['respLate'])⏰ متأخرة {{ $s['respDue']->diffForHumans(null, true) }}
                @else تبقّى {{ now()->diffForHumans($s['respDue'], true) }}@endif</b>
        </div>
        <div class="sp-track {{ $s['resLate'] ? 'bad' : '' }}">
            <span>الحل</span><i style="--w:{{ $used($t->created_at, $s['resDue']) }}%"></i>
            <b>@if ($s['resLate'])🚨 متأخرة {{ $s['resDue']->diffForHumans(null, true) }}@else تبقّى {{ now()->diffForHumans($s['resDue'], true) }}@endif</b>
        </div>
        @if ($t->status)<span class="bdg {{ hub_tone($t->status) }}">{{ $t->status }}</span>@endif
    </article>
@empty
    @include('partials.empty', ['icon' => '🎉', 'text' => 'لا تذاكر مفتوحة — الطابور نظيف'])
@endforelse
</div>
<details class="tk-more"><summary>ربط المتاجر والتطبيقات وضبط المهل</summary>
    <p>تذاكر المتاجر والتطبيقات: أنشئها عبر <span class="mono ltr">POST /api/v1/tickets</span> بحقل <span class="mono ltr">extId</span> لمعرّفها الخارجي و<span class="mono ltr">appId</span> لربطها بالتطبيق — تدخل الطابور بمؤقتاتها فوراً.</p>
    <p>قواعد الاستجابة والحل تُضبط من الإعدادات (sla.rules).</p></details>
@endsection
