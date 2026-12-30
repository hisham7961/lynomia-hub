{{-- ودجة: نبضُ الأتمتة ١٤ يوماً من سجلّ التشغيل. لا تشغيلَ ⇒ لا بطاقة --}}
@if (! empty($data['total']))
<div class="card kid">
    <h3>🪄 نبض الأتمتة <a class="btn ghost xs msauto" href="{{ route('flows.index') }}">المسارات</a></h3>
    <div class="pulse"><b>{{ number_format($data['total']) }}</b> تشغيلاً خلال ١٤ يوماً
        @if ($data['failed'])<span class="bdg bad">تعثّر {{ $data['failed'] }}</span>@else<span class="bdg ok">بلا تعثّر</span>@endif</div>
    @include('lds.chart', ['type' => 'bar', 'height' => 130, 'title' => 'تشغيل المسارات يومياً', 'labels' => $data['labels'],
        'series' => [['name' => 'نجح', 'data' => $data['ok'], 'color' => 'var(--c1)'], ['name' => 'تعثّر', 'data' => $data['bad'], 'color' => 'var(--c4)']]])
</div>
@endif
