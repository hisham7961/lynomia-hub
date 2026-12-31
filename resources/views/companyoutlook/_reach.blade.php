{{-- هل نصل؟ --}}
@php $r = $o['reach']; $y = $r['year_end']; $f = $r['forecast']; $tone = ['yes' => 'good', 'done' => 'good', 'likely' => '', 'maybe' => 'warn', 'unlikely' => 'warn', 'no' => 'bad', 'missed' => 'bad'][$y['reach'] ?? ''] ?? '';
    $points = array_map(fn ($m) => ['label' => $m['month'], 'actual' => $m['total']['actual'], 'expected' => $m['total']['expected'], 'low' => $m['total']['low'], 'high' => $m['total']['high'], 'line' => $m['total']['plan']], $r['months']);
    // المتقطّعُ يبدأ من آخر ما حصل
    $last = array_key_last(array_filter($points, fn ($p) => $p['actual'] !== null));
    if ($last !== null && isset($points[$last + 1])) $points[$last] = ['expected' => $points[$last]['actual'], 'low' => $points[$last]['actual'], 'high' => $points[$last]['actual']] + $points[$last];
    $budgetUrl = $o['budgets_on'] && $r['budget_reason'] === null ? route('companyoutlook.budget', ['company' => $company, 'basis' => $o['basis'], 'year' => $r['year']]) : null; @endphp
<section class="sl-change olk" id="reach" aria-labelledby="olk-h1">
<h3 id="olk-h1">هل نصل؟ <small class="dfr-when">{{ $r['label'] }}، سنةٌ تبدأ {{ $on($r['year']) }}</small></h3>
@if ($r['state'] !== 'ok')<p class="sl-note bad">{{ $r['reason'] }}.</p>
@else
<p class="olk-say {{ $tone }}">{{ $o['verdict'] }}.</p>
@if ($r['closed'])<p class="sl-note bad">{{ $dated($r['closed']) }}.</p>@endif
@if ($r['plan'] !== null || ($y['expected'] ?? null) !== null)
<dl class="olk-nums">
    @if (($y['expected'] ?? null) !== null)<div class="big"><dt>نتوقع نهايةَ السنة</dt><dd><bdi dir="ltr">{{ $money($y['expected']) }}</bdi> <small>{{ $cur }}</small></dd><dd class="sub">@if ($y['low'] !== null)بين <bdi dir="ltr">{{ $money($y['low']) }}</bdi> و<bdi dir="ltr">{{ $money($y['high']) }}</bdi>@else بلا مدى: المحاولاتُ على هذا البُعد {{ $y['tries'] }}، ويلزم {{ \App\Support\Metrics\Planning\Forecast::MIN_TRIES }}@endif</dd></div>
    @elseif (($y['actual'] ?? null) !== null)<div class="big"><dt>انتهت السنةُ على</dt><dd><bdi dir="ltr">{{ $money($y['actual']) }}</bdi> <small>{{ $cur }}</small></dd></div>@endif
    @if ($r['plan'] !== null)<div><dt>الموازنة</dt><dd><bdi dir="ltr">{{ $money($r['plan']) }}</bdi></dd></div>@endif
    @if ($r['so_far'])<div><dt>حتى نهاية {{ $on($r['so_far']['to']) }}</dt><dd><bdi dir="ltr">{{ $money($r['so_far']['actual']) }}</bdi></dd><dd class="sub">{{ ['on' => 'على الموازنة', 'better' => 'أفضلُ منها', 'worse' => 'أسوأُ منها'][$r['so_far']['standing']] }}: <bdi dir="ltr">{{ $money($r['so_far']['difference'], true) }}</bdi>@if ($r['so_far']['pct'] !== null) <bdi dir="ltr">({{ $money($r['so_far']['pct'], true) }}%)</bdi>@endif</dd></div>@endif
    @if ($r['left'] && $r['left']['months'] > 0)<div><dt>المتبقّي</dt><dd><bdi dir="ltr">{{ $money($r['left']['amount']) }}</bdi></dd><dd class="sub">@if ($r['left']['monthly'] === null){{ $o['basis'] === 'books.expense' ? 'استُنفدت قبل نهاية السنة' : 'بلغناها قبل نهاية السنة' }}@elseif ($r['left']['months'] === 1)في {{ \App\Support\Platform\Counted::of($r['left']['days'], 'day') }}@else<bdi dir="ltr">{{ $money($r['left']['monthly']) }}</bdi> في الشهر، والباقي {{ \App\Support\Platform\Counted::of($r['left']['days'], 'day') }}@endif</dd></div>@endif
</dl>
@endif
@if ($r['parts'])<p class="olk-parts">الفرقُ عن الموازنة منه <b><bdi dir="ltr">{{ $money($r['parts']['quantity'], true) }}</bdi></b> من الكميّة ({{ $money($r['parts']['units']) }} قطعةً مقابل {{ $money($r['parts']['planned_units']) }})، و<b><bdi dir="ltr">{{ $money($r['parts']['rest'], true) }}</bdi></b> @if ($r['parts']['price'] !== null)من متوسط السعر: السعرُ نفسُه أو مزيجُ الأصناف.@else من متوسط السعر وممّا بيع بلا قطع، كالتوصيل والخدمات، وهو <bdi dir="ltr">{{ $money($r['parts']['other']) }}</bdi>. ولا تقول الموازنةُ كم يُنتظر منه، فلا يُفصل عن السعر.@endif</p>
@elseif ($r['parts_reason'])<p class="dfr-was">{{ $r['parts_reason'] }}.</p>@endif
@include('companyoutlook._chart', ['points' => $points, 'say' => 'مجموعُ ' . $r['label'] . ' منذ أوّل السنة شهراً بشهر. ' . $o['verdict'], 'done' => 'ما حصل، مجموعاً منذ أوّل السنة', 'ahead' => 'ما نتوقعه', 'range' => 'المدى: يسع 8 من كلِّ 10 أخطاءٍ وقعنا فيها من قبل، وما لم يقع مثلُه ليس فيه', 'line' => 'الموازنة'])
@if ($f && $f['state'] === 'ok')<p class="dfr-was">{{ $f['basis'] }}.</p>@elseif ($f)<p class="sl-note">لا توقع: {{ $f['reason'] }}.</p>@endif
@if ($r['notes'])<ul class="sl-notes">@foreach (array_unique($r['notes']) as $n)<li>{{ $dated($n) }}</li>@endforeach</ul>@endif
<details class="sl-table"><summary>الأرقامُ شهراً بشهر</summary><div class="tblwrap"><table class="tbl olk-tbl"><thead><tr><th scope="col">الشهر</th>@if ($r['plan'] !== null)<th scope="col">الموازنة</th>@endif<th scope="col">ما حصل</th><th scope="col">ما نتوقعه</th><th scope="col">مداه</th></tr></thead>
    <tbody>@foreach ($r['months'] as $m)<tr><th scope="row">{{ $on($m['month']) }}@if ($m['state'] === 'current') <small>لم يكتمل</small>@endif</th>@if ($r['plan'] !== null)<td class="mono"><bdi dir="ltr">{{ $money($m['plan']) }}</bdi></td>@endif
        <td class="mono"><bdi dir="ltr">{{ $m['state'] === 'ahead' ? '' : $money($m['actual']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $m['expected'] === null ? '' : $money($m['expected']) }}</bdi></td><td class="mono">@if ($m['low'] !== null)<span class="olk-span"><bdi dir="ltr">{{ $money($m['low']) }}</bdi> إلى <bdi dir="ltr">{{ $money($m['high']) }}</bdi></span>@endif</td></tr>@endforeach</tbody></table></div></details>
@if ($f && $f['state'] === 'ok')
<details class="sl-table"><summary>كيف نتوقع، وكم أصبنا من قبل</summary>
    <p class="dfr-was">«{{ $f['method_label'] }}»: {{ $f['method_text'] }}. اختيرت لأنها كانت أقلَّ خطأً على شهورٍ مضت قبل أن تُقاس، ولم تُختر على ما تُقاس به.</p>
    @if ($f['tried'])<div class="tblwrap"><table class="tbl olk-tbl"><thead><tr><th scope="col">الشهر</th><th scope="col">قلنا قبل أن يبدأ</th><th scope="col">وكان</th></tr></thead><tbody>@foreach (array_reverse($f['tried']) as $x)<tr><th scope="row">{{ $on($x['month']) }}</th><td class="mono"><bdi dir="ltr">{{ $money($x['said']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($x['was']) }}</bdi></td></tr>@endforeach</tbody></table></div>@endif
</details>
@endif
@if ($budgetUrl)<p class="olk-go"><a class="btn {{ $r['budget'] ? 'ghost' : 'p' }} sm" href="{{ $budgetUrl }}">{{ $r['budget'] ? 'افتح الموازنة ونسخها' : ($o['can']['write'] ? 'اكتب موازنةَ ' . $r['label'] : 'افتح الموازنة') }}</a></p>@endif
@endif
</section>
