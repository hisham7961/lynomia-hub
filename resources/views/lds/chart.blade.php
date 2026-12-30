{{-- LDS · مخطّطٌ تفاعليّ (lds.js). يتوقّع: $labels[] و$series[] = {name, data[], type?, color?}،
     واختيارياً $type (bar|line|area) و$title و$unit و$target و$height.
     الجدولُ داخله هو الأصل: يقرؤه القارئُ الشاشيّ وتقرؤه الصفحةُ بلا سكربت.
     وحالاتُه تُقال (F-014): بلا رقمٍ واحدٍ يُكتب $empty مكان الرسم، والفترةُ التي لا رقمَ لها (null) مخطّطةٌ وتُسمَّى تحته ومعها $gap سببُها. --}}
@php
    $ldsSeries = array_values(array_map(fn ($s) => ['name' => $s['name'], 'data' => array_values($s['data'])]
        + array_intersect_key($s, ['type' => 1, 'color' => 1]), $series));
    $ldsPayload = ['type' => $type ?? 'bar', 'title' => $title ?? '', 'unit' => $unit ?? '', 'height' => $height ?? 220,
                   'target' => $target ?? null, 'labels' => array_values(array_map('strval', $labels)), 'series' => $ldsSeries];
    // كما في lds.js: ثلاثُ خاناتٍ حين يحملها الرقم (12.345 د.ك)، والنسبةُ خانتان
    $ldsNum = fn ($v) => rtrim(rtrim(number_format((float) $v, in_array($unit ?? '', ['٪', '%'], true) ? 2 : 3), '0'), '.');
    $ldsAll = array_merge([], ...array_column($ldsSeries, 'data'));
    $ldsHoles = count(array_filter($ldsAll, 'is_null'));
@endphp
@if ($ldsHoles === count($ldsAll))
<p class="lds-nil">{{ $empty ?? 'لا قياسَ في هذه الفترة بعد، فلا يُرسم شيء.' }}</p>
@else
<figure class="lds-chart" @if (! empty($title)) aria-label="{{ $title }}" @endif>
    <script type="application/json">@json($ldsPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE)</script>
    @if (count($ldsSeries) > 1 || $ldsHoles)
        <div class="lds-legend">@if (count($ldsSeries) > 1)@foreach ($ldsSeries as $i => $s)<span aria-hidden="true"><i style="background:{{ $s['color'] ?? 'var(--c' . ($i % 6 + 1) . ')' }}"></i>{{ $s['name'] }}</span>@endforeach @endif
            @if ($ldsHoles)<span><i class="nul" aria-hidden="true"></i>المخطَّطُ بلا قياس، وليس صفراً{{ empty($gap) ? '' : ': ' . $gap }}</span>@endif</div>
    @endif
    <details><summary>الأرقام جدولاً</summary>
        <table class="mini"><thead><tr><th></th>@foreach ($ldsSeries as $s)<th>{{ $s['name'] }}</th>@endforeach</tr></thead>
            @foreach ($ldsPayload['labels'] as $i => $l)<tr><td>{{ $l }}</td>@foreach ($ldsSeries as $s)<td class="mono">{{ $s['data'][$i] === null ? '—' : $ldsNum($s['data'][$i]) }}{{ ! empty($unit) && $s['data'][$i] !== null ? ' ' . $unit : '' }}</td>@endforeach</tr>@endforeach
        </table>
    </details>
</figure>
@endif
