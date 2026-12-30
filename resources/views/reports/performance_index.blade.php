@extends('layouts.app')
@section('title', 'تقارير الأداء')
@section('content')
<div class="hero">
    <div>
        <h2>📈 تقارير الأداء <span class="bdg i">🤖 ذكاء اصطناعي</span></h2>
        <div class="sub">يراها المالكُ والموارد البشريّة والمديرُ المباشر — ولا يراها الموظّفُ نفسُه.</div>
    </div>
</div>

@if ($why)
    <div class="pe-say"><span class="bdg wn">متوقّف</span> <span class="sub">{{ $why }}</span></div>
@endif

<form method="get" class="pe-ask">
    <label>بحثٌ بالاسم<br><input type="search" name="q" class="in" value="{{ $q }}"></label>
    <button class="btn sm">بحث</button>
</form>

<div class="pe-files">
        @forelse ($emps as $e)
            @php $lr = $latest[$e->id] ?? null; $lf = (array) ($lr?->facts ?? []); $cp = $masked ? null : ($lf['reports']['compliance_pct'] ?? null); @endphp
            <a href="{{ route('reports.performance.show', $e->id) }}" class="{{ $lr === null ? 'void' : '' }}">
                <span class="tab">{{ $lr?->period ?? '—' }}</span>
                <b>{{ $e->name }}</b><small>{{ implode('، ', array_filter([$e->title, $e->dept])) }}</small>
                @if ((string) $e->manager_id === $me)<span class="bdg g">مرؤوسٌ مباشر</span>@endif
                <span class="cp" style="--v:{{ (int) $cp }}%"><i></i><b>{{ $cp === null ? '—' : $cp . '٪' }}</b> الامتثال</span>
                <span class="foot">@if ($lr === null)<span class="bdg">لم يُولَّد</span>
                    @elseif ($lr->status === 'failed')<span class="bdg bad">أخفق ({{ $lr->error_code }})</span>
                    @else<span class="bdg ok">مولَّد</span>@endif<small>{{ optional($lr?->generated_at)->format('Y-m-d H:i') ?: '—' }}</small></span>
            </a>
        @empty
            @include('partials.empty', ['text' => 'لا موظّفين في نطاقك', 'icon' => '📈'])
        @endforelse
</div>
@endsection
