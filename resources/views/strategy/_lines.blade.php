{{-- سطورُ الخطة: الشريطُ ما تحقق والعلامةُ ما كان يُنتظر حتى يومها. يتوقع $lines، و$moved و$extra (اختياريّان) --}}
@php
    use App\Support\Insights\Strategy\PlanStanding;
    $num = fn ($v) => \App\Support\Money\Figure::digits($v === null ? null : (string) $v);
    $from = ['measured' => 'مقيس', 'by_hand' => 'كُتب باليد', 'mixed' => 'بعضه مقيس وبعضه كُتب باليد'];
    $tone = ['late' => 'dn', 'behind' => 'dn', 'stopped' => 'dn', 'on_track' => 'up', 'done' => 'up'];
@endphp
<ol class="sl-bars one">@foreach ($lines as $l)
    <li class="{{ $tone[$l['state']] ?? 'none' }}">
        <div class="who"><b>@if ($l['link'] ?? null)<a href="{{ $l['link'] }}">{{ $l['name'] }}</a>@else{{ $l['name'] }}@endif</b>
            <small><em>{{ PlanStanding::STATES[$l['state']] }}</em>، {{ PlanStanding::KINDS[$l['kind']] }}@if ($l['due']) حتى <bdi>{{ $l['due'] }}</bdi>@endif{{ '' }}@if ($l['person'])، {{ $l['person'] }}@endif
                @if ($l['why'])<br>{{ $l['why'] }}.@endif
                @if ($l['record_name'])<br>المشروع: {{ $l['record_name'] }}{{ $l['record_status'] ? '، ' . $l['record_status'] : '' }}@endif
                @foreach ($l['notes'] as $x)<br>{{ $x }}@endforeach
                @if ($l['said'] ?? null)<br><b>لماذا: {{ $l['said'] }}</b>@endif</small></div>
        <div class="track" aria-hidden="true">@if ($l['pct'] !== null)<i style="--w:{{ max(0, min(100, $l['pct'])) }}%"></i>@endif @if ($l['expected'] !== null && $l['state'] !== 'done')<s style="--w:{{ min(99, $l['expected']) }}%"></s>@endif</div>
        <div class="val">@if ($l['kind'] === 'measure' && $l['value'] !== null){{ $num(PlanStanding::plain($l['value'])) }}<small>من {{ $num($l['target']) }} {{ \App\Support\Money\CurrencyCode::label((string) $l['unit']) }}، {{ $l['pct'] }}٪</small>
            @elseif ($l['pct'] !== null){{ $l['pct'] }}٪@else<small>بلا رقم</small>@endif
            <small>@if ($m = $moved[$l['key']] ?? null){{ $m['was'] ? 'كان «' . $m['was'] . '»' : 'كان ' . $m['from'] . '٪' }}@elseif ($l['expected'] !== null && $l['state'] !== 'done')المنتظر {{ $l['expected'] }}٪@endif</small>
            @if ($l['source'] && $l['pct'] !== null)<small>{{ $from[$l['source']] }}@if ($l['period'])، من <bdi>{{ $l['period']['from'] }}</bdi> إلى <bdi>{{ $l['period']['to'] }}</bdi>@elseif ($l['as_of'])، {{ $l['source'] === 'by_hand' ? 'آخر تعديل ' : '' }}<bdi>{{ $l['as_of'] }}</bdi>@endif</small>@endif</div>
        @if ($l['parts'])<details class="sl-table"><summary>النتائج التي يُحسب منها</summary><div class="tblwrap"><table>
            <thead><tr><th scope="col">النتيجة</th><th scope="col">القيمة</th><th scope="col">من</th><th scope="col">إلى</th><th scope="col">التقدم</th><th scope="col">الوزن</th><th scope="col">المصدر</th></tr></thead>
            <tbody>@foreach ($l['parts'] as $p)<tr><th scope="row">{{ $p['name'] }}@if (! $p['counted']) (أُضيفت بعد الاعتماد)@endif</th><td class="mono">{{ $p['value'] === null ? 'لا نعرف' : $num($p['value']) . ' ' . $p['unit'] }}</td><td class="mono">{{ $num($p['start']) }}</td><td class="mono">{{ $num($p['target']) }}</td>
                <td>{{ $p['pct'] === null ? ($p['why'] ?? 'لا نعرف') : $p['pct'] . '٪' }}@if ($p['pct'] !== null && $p['why']) ({{ $p['why'] }})@endif</td><td class="mono">{{ $p['counted'] && $p['weight'] !== null ? $num($p['weight']) : '—' }}</td><td>{{ $p['by_hand'] ? 'كُتب باليد' : 'مقيس' }}@if ($p['as_of']){{ $p['by_hand'] ? '، آخر تعديل' : '' }} <bdi>{{ $p['as_of'] }}</bdi>@endif</td></tr>@endforeach</tbody></table></div></details>@endif
        @if ($extra ?? null)@includeWhen($l['kind'] === 'initiative', 'strategy._project', ['l' => $l] + $extra)@endif
    </li>@endforeach</ol>
