@extends('layouts.app')
@section('title', 'لوحة التسليم التشغيليّة')
@section('content')


{{-- لوحةُ PSA التشغيليّة (Work OS · الطور D · WP-D.3 · §17) — تجميعٌ فوق سكّة
     العرض→المشروع: خمسُ طبقاتٍ تشخيصيّةٍ للمشاريع الخارجية، كلٌّ من محرّكٍ قائمٍ
     يُقرأ لا يُعاد حسابُه. داخليّةٌ حصراً (PortalGuard + projects:v). --}}
<div class="hero">
    <div>
        <h2>🛰️ لوحة التسليم التشغيليّة</h2>
        <div class="sub">المشاريعُ الخارجيةُ في حاراتٍ تشخيصيّة — والمشروعُ الواحد قد يسير في أكثر من حارة.</div>
    </div>
    <a class="btn ghost sm" href="{{ route('delivery.psa', ['fresh' => 1]) }}">↻ تحديث</a>
</div>

@include('partials.cc.freshness', ['at' => $at, 'ttl' => 0])

{{-- الطبقاتُ الخمس — كلٌّ بطاقةٌ فيها صفوفُها مرتَّبةً حتميّاً (status ثم id) --}}
<div class="pe-lanes">
    @foreach ($lanes as $lane)
        <section class="{{ $lane['count'] > 0 || $lane['hidden'] ? '' : 'void' }}">
            <header>
                <b>{{ $lane['icon'] }} {{ $lane['label'] }}</b>
                <span class="badge {{ $lane['count'] > 0 ? ($lane['tone'] ?: '') : '' }}">{{ $lane['hidden'] ? 'محجوب' : $lane['count'] }}</span>
            </header>
            <div class="run">
            @forelse ($lane['rows'] as $r)
                <a class="row-lite" href="{{ route('m.show', ['projects', $r['id']]) }}">
                    <div class="t">
                        <span>{{ $r['name'] }}</span>
                        {{-- الصحةُ من hub_project_health — لونُها بعتبةِ ActionCenter نفسِها --}}
                        <span class="badge {{ $r['health'] === null ? '' : ($r['health'] < 55 ? 'bad' : ($r['health'] < 80 ? 'wn' : 'ok')) }}"
                              title="صحةُ المشروع">{{ $r['health'] ?? 'محجوب' }}</span>
                    </div>
                    <div class="sub">
                        <span>{{ $r['status'] ?: '—' }}</span>
                        @if ($lane['key'] === 'milestones' && ! empty($r['due']))
                            · <span class="txt-bad">💳 {{ $r['due']['count'] }} معلم{{ $r['due']['by'] ? ' · ' . implode('، ', array_map(fn ($c, $v) => number_format($v, 3) . ' ' . $c, array_keys($r['due']['by']), $r['due']['by'])) : '' }}</span>
                        @endif
                        @if ($lane['key'] === 'blocked' && ! empty($r['hold']))
                            · <span class="txt-bad">⛔ {{ $r['hold'] }}</span>
                        @elseif ($r['blocked'] && $lane['key'] !== 'blocked')
                            · <span class="txt-bad" title="محجوبٌ داخلياً">⛔</span>
                        @endif
                    </div>
                </a>
            @empty
                <p class="sub">{{ $lane['hidden'] ? 'ما تُبنى منه هذه الطبقة محجوب عن دورك' : 'لا شيء في هذه الطبقة' }}</p>
            @endforelse
            </div>
        </section>
    @endforeach
</div>

<details class="pe-how"><summary>كيف تُقرأ الحارات؟</summary><p>
        الطبقاتُ <b>تشخيصيّةٌ لا متنافية</b>: مشروعٌ «في خطر» يبقى «نشطاً» — الخطرُ
        إبرازٌ مُرشَّح لا حالةُ حياةٍ بديلة، فلا يُنقَل المشروعُ من عموده في الـkanban.
        «محجوبٌ داخلياً» و«معالمُ مستحقة» إشاراتٌ إضافيّة: الأولى من علَمٍ صريحٍ على
        المشروع، والثانية من معالمِ عرضٍ بُلغت ولم تُفوتَر (بلا ازدواجِ فوترة).</p></details>

@endsection
