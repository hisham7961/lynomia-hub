{{-- شركاتٌ على الأسابيع نفسِها بمقياسٍ واحدٍ لكلِّ عملة (`Charts\SideBySide`). $c · $question · $url(شركة) --}}
@php $wk = $c['weeks']; $last = count($wk) - 1; $fig = fn (array $b) => \App\Support\Money\Figure::digits($b['value']); @endphp
<section class="ch-side" aria-labelledby="ch-side" data-side><h4 id="ch-side">{{ $question }}</h4>
    <p class="tk-hint">الأسبوع <bdi dir="ltr" data-week>{{ $wk[$last]['from'] }} … {{ $wk[$last]['to'] }}</bdi> <input type="range" min="0" max="{{ $last }}" value="{{ $last }}" aria-label="الأسبوع المعروض مبلغُه" aria-valuetext="{{ $wk[$last]['from'] }} … {{ $wk[$last]['to'] }}" hidden></p>
    @foreach ($c['sets'] as $s)@php $unit = \App\Support\Money\CurrencyCode::label($s['currency']); @endphp
    @if (count($c['sets']) > 1)<p class="tk-hint">بـ{{ $unit }}، ومقياسُها وحدَها</p>@endif
    <ul>@foreach ($s['items'] as $x)<li><p><a href="{{ $url($x['key']) }}">{{ $x['name'] }}</a> <b><span data-now>{{ $fig($x['bars'][$last]) }}</span> <small>{{ $unit }}</small></b></p>
        <div class="bars" aria-hidden="true">@foreach ($x['bars'] as $i => $b)<i class="{{ $b['tall'] === null ? 'none' : '' }} {{ $i === $last ? 'at' : '' }}" @if ($b['tall'] !== null) style="--h:{{ $b['tall'] }}%"@endif data-v="{{ $fig($b) }}" data-w="{{ $wk[$i]['from'] }} … {{ $wk[$i]['to'] }}"></i>@endforeach</div></li>@endforeach</ul>@endforeach
    @if ($c['silent'])<p class="tk-hint">بلا أيّامٍ معروفةٍ بعد: {{ implode('، ', $c['silent']) }}.</p>@endif
    <details class="sl-table"><summary>الأسابيع جدولاً</summary><div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">الأسبوع</th>@foreach ($c['sets'] as $s)@foreach ($s['items'] as $x)<th scope="col">{{ $x['name'] }} ({{ \App\Support\Money\CurrencyCode::label($s['currency']) }})</th>@endforeach @endforeach</tr></thead>
        <tbody>@foreach (array_reverse($wk, true) as $i => $w)<tr><th scope="row"><bdi dir="ltr">{{ $w['from'] }}</bdi> إلى <bdi dir="ltr">{{ $w['to'] }}</bdi></th>@foreach ($c['sets'] as $s)@foreach ($s['items'] as $x)<td class="mono"><bdi dir="ltr">{{ $fig($x['bars'][$i]) }}</bdi></td>@endforeach @endforeach</tr>@endforeach</tbody></table></div></details>
</section>
