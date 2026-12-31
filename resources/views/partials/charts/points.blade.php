{{-- رقمان لكلِّ صنف (`Charts\Points`). $c · $question · $cur · $fig(مبلغ) · $url(مفتاحُ الصنف) · $items كلُّ ما قُرئ · $more ما لم يُذكر --}}
<section class="sl-why" aria-labelledby="ch-points"><h3 id="ch-points">{{ $question }}</h3>
    <p class="ch-dkey"><span><i class="pt"></i> بقي منه</span><span><i class="pt loss"></i> بيع بأقلَّ من تكلفته</span></p>
    <div class="ch-points"><p class="up" aria-hidden="true">الهامش من المبيع</p>
        <div class="axis" aria-hidden="true">@foreach ($c['up'] as $t)<span style="--y:{{ $t['at'] }}%">{{ $t['text'] }}</span>@endforeach</div>
        <div class="field">@foreach ($c['up'] as $t)<i class="rule" style="--y:{{ $t['at'] }}%"></i>@endforeach<i class="rule zero" style="--y:{{ $c['zero'] }}%"></i>
            <ul data-roam aria-label="{{ $question }}">@foreach ($c['marks'] as $m)@php $say = $m['name'] . ': مبيعُه ' . $fig($m['revenue']) . ' ' . $cur . '، وبقي منه ' . $fig($m['margin']) . ' (' . $m['pct'] . '%)'; @endphp
                <li style="--x:{{ $m['x'] }}%;--y:{{ $m['y'] }}%"><a class="{{ $m['loss'] ? 'loss' : '' }}" href="{{ $url($m['key']) }}" aria-label="{{ $say }}" data-say="{{ $say }}"></a>@if (isset($m['wide']) || isset($m['slim']))<span aria-hidden="true" class="{{ 'w-' . ($m['wide'] ?? 'none') }} {{ 'n-' . ($m['slim'] ?? 'none') }}">{{ $m['name'] }}</span>@endif</li>@endforeach</ul></div>
        <div class="ticks" aria-hidden="true">@foreach ($c['across'] as $t)<span style="--x:{{ $t['at'] }}%">{{ $t['text'] }}</span>@endforeach</div>
        <p class="across" aria-hidden="true">المبيع ({{ $cur }})</p></div>
    <p class="ch-read" data-read aria-hidden="true">مُرَّ على نقطةٍ لترى صنفَها.</p>
    @if ($c['unknown'])<p class="sl-note">ليس في الرسم لأن في بنوده ما لا تكلفةَ له: {{ implode('، ', array_slice(array_column($c['unknown'], 'name'), 0, 6)) }}@if (count($c['unknown']) > 6)، ومعها {{ count($c['unknown']) - 6 }} في الجدول@endif.</p>@endif
    @if ($c['off'])<p class="sl-note bad">خسارتُه تجاوزت مبيعَه فلم يسعه الرسم: {{ implode('، ', array_map(fn ($x) => $x['name'] . ' (' . $x['pct'] . '%)', $c['off'])) }}.</p>@endif
    <details class="sl-table"><summary>الأصناف جدولاً</summary><div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">الصنف</th><th scope="col">المبيع ({{ $cur }})</th><th scope="col">التكلفة</th><th scope="col">الهامش</th><th scope="col">من المبيع</th></tr></thead>
        <tbody>@foreach ($items as $x)<tr><th scope="row"><a href="{{ $url($x['key']) }}">{{ $x['name'] }}</a></th><td class="mono"><bdi dir="ltr">{{ $fig($x['revenue']) }}</bdi></td>@if ($x['margin'] === null)<td colspan="3">غير معلوم: {{ \App\Support\Platform\Counted::of($x['missing'], 'entry_line') }} بلا تكلفة</td>@else<td class="mono"><bdi dir="ltr">{{ $fig($x['cost']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $fig($x['margin']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $x['pct'] === null ? 'بلا نسبة' : $x['pct'] . '%' }}</bdi></td>@endif</tr>@endforeach</tbody></table></div></details>
    @if ($more)<p class="sub">الأكثرُ مبيعاً وما خسر. وغيرُها ممّا بيع أقلَّ من الأصناف: {{ $more }}.</p>@endif
</section>
