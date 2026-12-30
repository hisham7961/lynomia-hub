@extends('layouts.app')
@section('title', 'الجلسات الميدانية')
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>العمليات الميدانية</span><span aria-hidden="true">‹</span><b>جلسات التتبّع</b></nav>
        <h2>🧭 جلسات التتبّع الميدانيّ</h2>
        <div class="sub">مساراتُ اليوم الميدانيّ — تُسجَّل ضمن جلسةٍ مصرَّحٍ بها فقط، لا تتبّعَ خارجها</div>
    </div>
</div>

@php $sMax = max(1, collect($sessions)->max(fn ($s) => (float) $s->distance_m)); @endphp
<div class="pe-trips">
        @forelse ($sessions as $s)
            <article class="{{ $s->status === 'نشطة' ? 'live' : '' }}">
                <div class="who"><b>{{ $names[$s->emp_id] ?? '—' }}</b><small class="mono">{{ substr((string) $s->field_day, 0, 10) }}</small></div>
                <div class="leg" aria-hidden="true"><i style="--v:{{ round((float) $s->distance_m / $sMax * 100) }}%"></i></div>
                <div class="far"><b>{{ $s->distance_m ? number_format($s->distance_m / 1000, 2) . ' كم' : '—' }}</b><small>{{ number_format((int) $s->point_count) }} نقطة، بدأت {{ $s->started_at ? \Illuminate\Support\Carbon::parse($s->started_at)->format('Y-m-d H:i') : '—' }}</small></div>
                @if ($s->status === 'نشطة')<span class="bdg wn">● نشطة</span>
                    @elseif ($s->status === 'منتهية')<span class="bdg g">منتهية</span>
                    @else<span class="bdg">{{ $s->status }}</span>@endif
                <a class="btn ghost xs" href="{{ route('field.route', $s->id) }}">🗺️ المسار</a>
            </article>
        @empty
            <p class="pe-none">لا جلسات تتبّع بعد</p>
        @endforelse
</div>
@endsection
