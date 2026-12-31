@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'لوحة المشرف الميداني')
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>العمليات الميدانية</span><span aria-hidden="true">‹</span><b>لوحة المشرف</b></nav>
        <h2>🧭 لوحة المشرف الميدانيّ</h2>
        <div class="sub">مخطّطٌ مقابل فعليّ هذا الشهر، وتغطيةُ الدورات، ونشاطُ المندوبين</div>
    </div>
    <a class="btn ghost sm" href="{{ route('field.sessions') }}">🗺️ جلسات التتبّع</a>
</div>

<section class="pe-road" style="--v:{{ min(100, (int) ($data['pct'] ?? 0)) }}%">
    <div class="pc"><b>{{ $data['pct'] !== null ? $data['pct'].'%' : '—' }}</b><span>نسبة الالتزام</span></div>
    <div class="track" aria-hidden="true"><i></i></div>
    <dl><div><dd>{{ $data['planned'] ?? 'محجوب' }}</dd><dt>زيارات مخطّطة (الشهر)</dt></div><div><dd>{{ $data['done'] ?? 'محجوب' }}</dd><dt>تمّت</dt></div><div class="{{ $data['missed'] ? 'bad' : '' }}"><dd>{{ $data['missed'] ?? 'محجوب' }}</dd><dt>فائتة</dt></div></dl>
</section>

<div class="pe-terr">
<section>
    <h3>تغطية الدورات النشطة</h3>
    <div class="rings">
    @forelse ($data['cycles'] ?? [] as $c)
        <a href="{{ route('m.show', ['cycles', $c['id']]) }}"><i class="{{ $c['cov']['pct'] === null ? 'nil' : '' }}" style="--v:{{ min(100, (int) ($c['cov']['pct'] ?? 0)) }}"><b>{{ $c['cov']['pct'] !== null ? $c['cov']['pct'] . '%' : '—' }}</b></i>
            <span>{{ \Illuminate\Support\Str::limit($c['name'], 40) }}<small>{{ $c['cov']['done'] ?? 'محجوب' }} / {{ $c['cov']['target'] === null ? 'محجوب' : ($c['cov']['target'] ?: '—') }}</small></span></a>
    @empty
        <p class="sub">{{ FieldMask::text('cycles', 'status', 'لا دورات نشطة الآن') }}</p>
    @endforelse
    </div>
</section>
<section>
    <h3>نشاط المندوبين (الشهر)</h3>
    @php $rMax = max(1, (int) collect($data['byRep'])->max('planned')); @endphp
    <ul class="reps">
        @forelse ($data['byRep'] ?? [] as $rep)
            @php $rp = (int) $rep->planned; $rd = (int) $rep->done; @endphp
            <li><b>{{ $repNames[$rep->emp_id] ?? '—' }}</b>
                <span class="lane" style="--m:{{ round($rp / $rMax * 100) }}%;--v:{{ round(min($rd, $rMax) / $rMax * 100) }}%" aria-hidden="true"><i></i></span>
                <small>تمّت {{ $rd }} من {{ $rp }} مخطّط</small>
                <span class="bdg {{ $rp && $rd/$rp >= 0.7 ? 'g' : ($rp && $rd/$rp >= 0.4 ? 'wn' : 'bad') }}">{{ $rp ? round($rd*100/$rp) : 0 }}%</span></li>
        @empty
            <li class="sub">{{ $data['byRep'] === null ? FieldMask::TEXT : 'لا زيارات مخطّطة هذا الشهر' }}</li>
        @endforelse
    </ul>
</section>
</div>
@endsection
