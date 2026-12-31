@use('App\Support\Platform\Modules\FieldMask')
{{-- بطاقة «الميزانية مقابل الفعلي» — تتوقع $row (الميزانية). الأبعاد الفارغة لا تقيّد --}}
@if ($row->basis)
@include('companyoutlook._record', ['b' => $row])
@else
@php
    $ba = hub_budget_actual($full);
    // المصروفُ من مستندات المالية، والنسبةُ والمتبقّي من طرفَيهما معاً
    $baA = ! FieldMask::hidden('budgets', ['amount', 'currency']);
    $baS = ! FieldMask::hidden('fin', ['total', 'currency']) && ! FieldMask::hidden('budgets', 'currency');
    $pct = $baA && $baS ? $ba['pct'] : null;
    $alert = (int) ($row->alert_pct ?: 0);
    $tone = $pct === null ? '' : ($pct >= 100 ? 'bad' : (($alert && $pct >= $alert) || $ba['other'] ? 'wn' : 'ok'));
    $cur = $row->currency ?: setting('app.currency', 'د.ك');
    $baNote = $baS ? \App\Support\Finance\BudgetActual::note($ba) : '';
    $baT = fn (bool $see, $v) => $see ? number_format($v, 2) . ' ' . $cur : FieldMask::TEXT;
@endphp
<section class="wq-tank {{ $tone }}"><h3>الميزانية مقابل الفعلي</h3>
    @if ($pct !== null)<div class="wq-vat" role="img" aria-label="استُهلك {{ $pct }}٪"><i style="--v:{{ min(100, max(0, $pct)) }}%"></i>@if ($alert)<s style="--v:{{ min(100, $alert) }}%"></s>@endif<b>{{ $pct }}٪</b></div>@endif
    <dl class="wq-facts"><div><dt>المخصص</dt><dd class="mono">{{ $baT($baA, $ba['amount']) }}</dd></div><div><dt>المستهلك فعلاً</dt><dd class="mono">{{ $baT($baS, $ba['spent']) }}</dd></div><div class="{{ $baA && $baS && $ba['remain'] < 0 ? 'late' : '' }}"><dt>المتبقي</dt><dd class="mono">{{ $baT($baA && $baS, $ba['remain']) }}</dd></div></dl>
    @if ($baNote !== '')<p class="wq-say {{ $ba['other'] ? 'wn' : '' }}">{{ $baNote }}</p>@endif
    <p class="wq-nil">@if (! $baA || ! $baS)نسبة الصرف محجوبة عن دورك.@elseif ($pct === null)لا مبلغ مخصص لهذه الميزانية — أدخل «المبلغ» لتعمل المقارنة.@elseif ($alert)حد التنبيه {{ $alert }}٪، {{ $pct >= $alert ? 'بلغته الميزانية' : ($ba['other'] ? 'ولا يُعرف أبُلغ: في الصرف ما لا سعر صرف لعملته' : 'لم يُبلغ بعد') }}@endif</p></section>
@endif
