{{-- LDS · مخطّطٌ تفاعليّ (lds.js). يتوقّع: $labels[] و$series[] = {name, data[], type?, color?}،
     واختيارياً $type (bar|line|area) و$title و$unit و$target و$height.
     الجدولُ داخله هو الأصل: يقرؤه القارئُ الشاشيّ وتقرؤه الصفحةُ بلا سكربت. --}}
@php
    $ldsSeries = array_values(array_map(fn ($s) => ['name' => $s['name'], 'data' => array_values($s['data'])]
        + array_intersect_key($s, ['type' => 1, 'color' => 1]), $series));
    $ldsPayload = ['type' => $type ?? 'bar', 'title' => $title ?? '', 'unit' => $unit ?? '', 'height' => $height ?? 220,
                   'target' => $target ?? null, 'labels' => array_values(array_map('strval', $labels)), 'series' => $ldsSeries];
    // كما في lds.js: ثلاثُ خاناتٍ حين يحملها الرقم (12.345 د.ك)، والنسبةُ خانتان
    $ldsNum = fn ($v) => rtrim(rtrim(number_format((float) $v, in_array($unit ?? '', ['٪', '%'], true) ? 2 : 3), '0'), '.');
@endphp
<figure class="lds-chart" @if (! empty($title)) aria-label="{{ $title }}" @endif>
    <script type="application/json">@json($ldsPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE)</script>
    @if (count($ldsSeries) > 1)
        <div class="lds-legend" aria-hidden="true">@foreach ($ldsSeries as $i => $s)<span><i style="background:{{ $s['color'] ?? 'var(--c' . ($i % 6 + 1) . ')' }}"></i>{{ $s['name'] }}</span>@endforeach</div>
    @endif
    <details><summary>الأرقام جدولاً</summary>
        <table class="mini"><thead><tr><th></th>@foreach ($ldsSeries as $s)<th>{{ $s['name'] }}</th>@endforeach</tr></thead>
            @foreach ($ldsPayload['labels'] as $i => $l)<tr><td>{{ $l }}</td>@foreach ($ldsSeries as $s)<td class="mono">{{ $s['data'][$i] === null ? '—' : $ldsNum($s['data'][$i]) }}{{ ! empty($unit) && $s['data'][$i] !== null ? ' ' . $unit : '' }}</td>@endforeach</tr>@endforeach
        </table>
    </details>
</figure>
