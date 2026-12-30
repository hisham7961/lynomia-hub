{{-- شريط الاتجاه (WP-1.5، spec §12 المستوى ٣) — يتوقع: $series[] = {at, value} من
     hub_metric_series، و$unit اختيارية، و$empty نصُّ الفراغ. بلا نقاطٍ لا يُرسم خطُّ
     صفرٍ كاذب — قياسٌ لم يقع ليس قياساً قيمتُه صفر، فالحالةُ الفارغة تصارح. --}}
@php $ccSpark = hub_metric_spark($series ?? [], 40); @endphp
@if (! $ccSpark)
    @include('partials.empty', ['text' => $empty ?? 'سيبدأ القياس من الآن', 'icon' => '📈'])
@else
    {{-- نقاطٌ يومية: الساعةُ فيها 00:00 كلُّها، فلا تُكتب --}}
    @php
        $ccDaily = collect($ccSpark)->every(fn ($p) => $p['at'] instanceof \Carbon\CarbonInterface && $p['at']->format('Hi') === '0000');
        $ccPoints = \App\Support\Reports\Charts\Gaps::fill($ccSpark);
    @endphp
    @include('lds.chart', ['type' => 'area', 'height' => 150, 'unit' => $unit ?? '',
        'title' => 'اتجاه ' . count($ccSpark) . ' نقطة قياس' . (! empty($unit) ? ' بوحدة ' . $unit : ''),
        'labels' => array_map(fn ($p) => $p['at'] instanceof \Carbon\CarbonInterface ? $p['at']->format($ccDaily ? 'm-d' : 'm-d H:i') : (string) $p['at'], $ccPoints),
        'series' => [['name' => $label ?? 'القيمة', 'data' => array_column($ccPoints, 'value')]]])
@endif
