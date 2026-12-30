{{-- متى يضيق النقد؟ --}}
@php $c = $o['cash']; $line = $c['expected'] ?? $c['recorded'];
    $points = [];
    if ($c['state'] === 'ok') {
        foreach ($c['past'] as $w) if ($w['day'] < $c['as_of']) $points[] = ['label' => $w['day'], 'at' => $w['day'], 'actual' => $w['amount'], 'line' => $c['floor']];
        $points[] = ['label' => $c['as_of'], 'at' => $c['as_of'], 'actual' => $c['opening'], 'expected' => $c['opening'], 'low' => $c['opening'], 'high' => $c['opening'], 'line' => $c['floor']];
        foreach ($c['days'] as $d) $points[] = ['label' => $d['day'], 'at' => $d['day'], 'expected' => $d['value'], 'low' => $d['low'], 'high' => $d['high'], 'line' => $c['floor']];
    } @endphp
<section class="sl-change olk" id="cash" aria-labelledby="olk-h2">
<h3 id="olk-h2">متى يضيق النقد؟ <small class="dfr-when">13 أسبوعاً@if ($c['state'] === 'ok') بعد {{ $on($c['as_of']) }}@endif</small></h3>
@if ($c['state'] !== 'ok')<p class="sl-note bad">{{ $c['reason'] }}.</p>
@else
<p class="olk-say {{ $line['below'] !== null ? 'bad' : (($line['may_below'] ?? null) !== null ? 'warn' : 'good') }}">{{ $o['cash_verdict'] }}.</p>
<dl class="olk-nums">
    <div class="big"><dt>أدنى نقطة</dt><dd><bdi dir="ltr">{{ $money($line['lowest']['amount']) }}</bdi> <small>{{ $cur }}</small></dd><dd class="sub">يومَ {{ $on($line['lowest']['day']) }}</dd></div>
    <div><dt>نقدُ الدفاتر في {{ $on($c['as_of']) }}</dt><dd><bdi dir="ltr">{{ $money($c['opening']) }}</bdi></dd></div>
    <div><dt>بعد 13 أسبوعاً</dt><dd><bdi dir="ltr">{{ $money($line['end']) }}</bdi></dd></div>
    <div><dt>الحدّ</dt><dd>@if ($c['floor'] === null)<span class="nil">لم يُكتب</span>@else<bdi dir="ltr">{{ $money($c['floor']) }}</bdi>@endif</dd>@if ($c['floor'] === null)<dd class="sub">فالقياسُ على الصفر</dd>@endif</div>
</dl>
@if ($c['expected'] === null)<p class="sl-note">المرسومُ ممّا هو مسجَّلٌ وحدَه، بلا مبيعاتٍ قادمةٍ ولا تكلفتها: {{ $c['expected_reason'] }}.</p>@endif
@include('companyoutlook._chart', ['points' => $points, 'say' => 'النقدُ أسبوعاً بأسبوعٍ فيما مضى، ويوماً بيومٍ فيما يأتي. ' . $o['cash_verdict'], 'done' => 'نقدُ الدفاتر', 'ahead' => $c['expected'] === null ? 'ممّا هو مسجَّلٌ وحدَه' : 'ما نتوقعه', 'range' => 'المدى: تحصيلٌ أسرعُ أو أبطأُ ممّا اعتدناه' . ($c['expected'] === null ? '' : '، ومبيعاتٌ في حدَّي توقعها'), 'line' => 'الحدّ'])
@if ($c['gaps'] || $c['notes'])<ul class="sl-notes">@foreach ([...$c['gaps'], ...$c['notes']] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
@php $cols = array_filter($c['basis'], fn ($b) => collect($c['weeks'])->contains(fn ($w) => ! \Brick\Math\BigDecimal::of($w['parts'][$b['key']])->isZero())); @endphp
<details class="sl-table"><summary>الرصيدُ أسبوعاً بأسبوع</summary><div class="tblwrap"><table class="tbl olk-tbl"><thead><tr><th scope="col">الأسبوع</th><th scope="col">أدنى يومٍ فيه</th><th scope="col">{{ $c['expected'] ? 'المتوقَّعُ في آخره' : 'من المسجَّل وحدَه في آخره' }}</th><th scope="col">مداه</th>@if ($c['expected'])<th scope="col">من المسجَّل وحدَه في آخره</th>@endif</tr></thead>
    <tbody>@foreach ($c['weeks'] as $w)@php [$low, $high] = $c['expected'] ? [$w['low'], $w['high']] : [$w['recorded_low'], $w['recorded_high']]; @endphp<tr @class(['now' => $w['week'] === ($line['below']['week'] ?? null)])><th scope="row">{{ $w['week'] }}<small>حتى {{ $on($w['to']) }}@if ($w['week'] === ($line['below']['week'] ?? null))، ينزل عن {{ $c['floor'] === null ? 'الصفر' : 'الحدّ' }}@endif</small></th>
        <td class="mono"><bdi dir="ltr">{{ $money($w['lowest']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($w['expected'] ?? $w['recorded']) }}</bdi></td><td class="mono">@if ($low !== null)<span class="olk-span"><bdi dir="ltr">{{ $money($low) }}</bdi> إلى <bdi dir="ltr">{{ $money($high) }}</bdi></span>@endif</td>@if ($c['expected'])<td class="mono"><bdi dir="ltr">{{ $money($w['recorded']) }}</bdi></td>@endif</tr>@endforeach</tbody></table></div></details>
<details class="sl-table"><summary>ما يدخل وما يخرج كلَّ أسبوع</summary><div class="tblwrap"><table class="tbl olk-tbl"><thead><tr><th scope="col">الأسبوع</th>@foreach ($cols as $b)<th scope="col">{{ $b['label'] }}@if (! $b['recorded']) <small>متوقَّع</small>@endif</th>@endforeach</tr></thead>
    <tbody>@foreach ($c['weeks'] as $w)<tr><th scope="row">{{ $w['week'] }}<small>حتى {{ $on($w['to']) }}</small></th>@foreach ($cols as $b)<td class="mono"><bdi dir="ltr">{{ $money($w['parts'][$b['key']]) }}</bdi></td>@endforeach</tr>@endforeach</tbody></table></div></details>
<details class="sl-table"><summary>من أين كلُّ رقم</summary>
    <dl class="olk-from">@foreach ($c['basis'] as $b)<div><dt>{{ $b['label'] }}</dt><dd>{{ $b['from'] }}.</dd></div>@endforeach</dl>
    @if ($c['items'])<div class="tblwrap"><table class="tbl olk-tbl"><thead><tr><th scope="col">التزامٌ في Hub</th><th scope="col">موعدُه</th><th scope="col">المبلغ</th></tr></thead><tbody>@foreach ($c['items'] as $x)<tr><th scope="row">{{ $x['name'] }}@if ($x['day'] !== $x['on'])<small>مضى موعدُه، فحُسب في أوّل يوم</small>@endif</th><td>{{ $on($x['on']) }}</td><td class="mono"><bdi dir="ltr">{{ $money($x['amount']) }}</bdi></td></tr>@endforeach</tbody></table></div>@endif
    @if ($c['same'])<h4 class="dfr-h4">وصل إلى الدفاتر، فحُسب منها وحدَها</h4>
    <p class="dfr-was">يُعرف بمبلغه، بضريبته أو بلا ضريبته، وقربِ موعده، لا باسم المورّد. فإن كان القيدُ لشيءٍ آخر فالخارجُ أكبرُ ممّا هنا.</p>
    <div class="tblwrap"><table class="tbl olk-tbl"><thead><tr><th scope="col">التزامٌ في Hub</th><th scope="col">موعدُه</th><th scope="col">المبلغ</th><th scope="col">قيدُه في الدفاتر</th></tr></thead><tbody>@foreach ($c['same'] as $x)<tr><th scope="row">{{ $x['name'] }}</th><td>{{ $on($x['day']) }}</td><td class="mono"><bdi dir="ltr">{{ $money($x['amount']) }}</bdi></td><td><bdi dir="ltr">{{ $x['document'] }}</bdi><small>{{ $on($x['document_day']) }}</small></td></tr>@endforeach</tbody></table></div>@endif
    @if ($c['twice'])<p class="dfr-was">مكتوبٌ في وحدتين فحُسب مرّة: {{ implode('، ', array_unique(array_map(fn ($x) => $x['name'] === $x['with'] ? $x['name'] : "«{$x['name']}» و«{$x['with']}»", $c['twice']))) }}.</p>@endif
</details>
@if ($o['can']['floor'])
<form method="POST" action="{{ route('companyoutlook.floor') }}" class="sl-ask olk-floor">@csrf<input type="hidden" name="company" value="{{ $company }}">
    <label>لا أريد أن ينزل النقدُ عن ({{ $cur }}) <input class="inp" name="floor" inputmode="decimal" dir="ltr" required value="{{ old('floor', $c['floor']) }}" @error('floor') aria-invalid="true" aria-describedby="olk-floor-e" @enderror></label><button class="btn">احفظ الحدّ</button></form>
@error('floor')<p class="sl-note bad" id="olk-floor-e" role="alert">{{ $message }}</p>@enderror
@endif
@endif
</section>
