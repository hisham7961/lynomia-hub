{{-- ماذا أفعل؟ ما تقوله الأرقام، ثم التجربة، ثم المهمّة --}}
@php $x = $o['levers']; $c = $o['cash']; $ct = $o['cash_trial']; $r = $o['reach']; $aging = fn (string $side, array $q = []) => route('companybooks.aging', ['company' => $company, 'side' => $side] + $q);
    $was = $c['expected'] ?? $c['recorded'] ?? null; $then = $ct['expected'] ?? $ct['recorded'] ?? null;
    $fall = fn (?array $l) => $l === null ? '—' : ($l['below'] === null ? 'لا ينزل' : 'الأسبوع ' . $l['below']['week']);
    $tried = $o['lever_words'] !== [];
    $diff = fn (?string $a, ?string $b) => $a === null || $b === null ? null : (string) \Brick\Math\BigDecimal::of($b)->minus($a); @endphp
<section class="sl-change olk" id="do" aria-labelledby="olk-h3">
<h3 id="olk-h3">ماذا أفعل؟</h3>
@if ($o['todo'])
<ul class="olk-todo">
@foreach ($o['todo'] as $d)
    <li>@switch($d['key'])
        @case('short')<b>ينقص <bdi dir="ltr">{{ $money($d['amount']) }}</bdi> {{ $cur }} عند أدنى نقطة، يومَ {{ $on($d['lowest_day']) }}.</b>
            <span>على العملاء <a href="{{ $aging('receivable') }}"><bdi dir="ltr">{{ $money($d['later']) }}</bdi></a> لا ننتظرها إلا بعد أسبوع الضيق، وللمورّدين <a href="{{ $aging('payable') }}"><bdi dir="ltr">{{ $money($d['bills']) }}</bdi></a> تُدفع قبله أو فيه.</span>@break
        @case('stuck')<b>على العملاء <bdi dir="ltr">{{ $money($d['amount']) }}</bdi> {{ $cur }} لا نعوّل عليها.</b><span>{{ $d['measured'] ? 'تأخّرت أكثرَ من كلِّ ما سُدّد من قبل' : 'فات موعدُها، ولا تكفي الفواتيرُ المسدَّدةُ لنعرف متى تُدفع' }} ({{ \App\Support\Platform\Counted::of($d['documents'], 'document') }}). <a href="{{ $aging('receivable', ['bucket' => 'older']) }}">افتح أقدمَها</a></span>@break
        @case('pace')@php [$need, $in, $rest] = $d['months'] === 1 ? [$d['amount'], 'في ' . \App\Support\Platform\Counted::of($d['days'], 'day'), null] : [$d['monthly'], 'في الشهر', $d['days']]; @endphp<b>@if ($o['basis'] === 'books.expense')لا يزيد المصروفُ على <bdi dir="ltr">{{ $money($need) }}</bdi> {{ $cur }} {{ $in }} لنبقى ضمن الموازنة.@else يلزم <bdi dir="ltr">{{ $money($need) }}</bdi> {{ $cur }} {{ $in }} لنبلغ الموازنة.@endif</b>@if ($rest !== null)<span>والباقي من السنة {{ \App\Support\Platform\Counted::of($rest, 'day') }}.</span>@endif @break
        @case('no_floor')<b>لم يُكتب حدٌّ للنقد.</b><span>{{ $o['can']['floor'] ? 'اكتبه في القسم السابق فيُقاس عليه ويُنبَّه.' : 'يكتبه المالك، وإلى أن يُكتب فالقياسُ على الصفر.' }}</span>@break
        @case('gaps')<b>التزاماتٌ لا يُعرف مبلغُها.</b><span>مذكورةٌ تحت رسم النقد. أكمِلها في سجلّاتها فيدخل مبلغُها.</span>@break
        @case('no_budget')<b>لا موازنةَ معتمدةٌ لهذا الرقم.</b><span>بلا موازنةٍ نعرف إلى أين نتجه لا هل نصل.</span>@break
    @endswitch</li>
@endforeach
</ul>
@elseif ($r['state'] === 'ok')<p class="sub">لا شيءَ في هذه الأرقام يستدعي فعلاً اليوم.</p>
@endif

@if ($o['forecast_on'])
<h4 class="dfr-h4" id="try">جرّب: ماذا لو؟</h4>
<p class="sub">حسابٌ فقط. لا يتغيّر سجلٌّ في Hub ولا في أودو.</p>
<form method="GET" action="{{ route('companyoutlook.index') }}#try" class="olk-try">
    @foreach ($keep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    @php $v = fn (string $k) => $asked[$k] ?? ($x[$k] == 0 ? '' : $x[$k]); @endphp
    <label>كميّةُ المبيعات (%) <input class="inp" name="sales" inputmode="text" dir="ltr" value="{{ $v('sales') }}" placeholder="-10"></label>
    <label>السعر (%) <input class="inp" name="price" inputmode="text" dir="ltr" value="{{ $v('price') }}" placeholder="5"></label>
    <label>يتأخّر التحصيل (يوم) <input class="inp" name="delay" inputmode="numeric" dir="ltr" value="{{ $v('delay') }}" placeholder="30"></label>
    <label>مصروفٌ جديد ({{ $cur ?: 'بعملة الشركة' }}) <input class="inp" name="expense" inputmode="decimal" dir="ltr" value="{{ $v('expense') }}" placeholder="0"></label>
    <label class="chk"><input type="checkbox" name="once" value="1" @checked($x['once'])> مرّةً واحدة، لا كلَّ شهر</label>
    <button class="btn p">احسب التجربة</button>
    @if ($tried)<a class="btn ghost" href="{{ route('companyoutlook.index', $keep) }}#try">عُد إلى الأصل</a>@endif
</form>
@if ($o['lever_error'])<p class="sl-note bad" role="alert">لم تُحسب التجربة: {{ $o['lever_error'] }}.</p>@endif
@if ($tried)
<div class="olk-ba" role="status">
    <p><b>لو:</b> {{ implode('؛ ', $o['lever_words']) }}.</p>
    <div class="tblwrap"><table class="tbl olk-tbl"><thead><tr><th scope="col"></th><th scope="col">الآن</th><th scope="col">بعد التجربة</th><th scope="col">الفرق</th></tr></thead><tbody>
        @if ($r['trial'])<tr><th scope="row">{{ $r['label'] }} في نهاية السنة</th><td class="mono"><bdi dir="ltr">{{ $money($r['year_end']['expected']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($r['trial']['expected']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($diff($r['year_end']['expected'], $r['trial']['expected']), true) }}</bdi></td></tr>@endif
        @if ($then)<tr><th scope="row">أدنى نقطةٍ للنقد</th><td class="mono"><bdi dir="ltr">{{ $money($was['lowest']['amount']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($then['lowest']['amount']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($diff($was['lowest']['amount'], $then['lowest']['amount']), true) }}</bdi></td></tr>
        <tr><th scope="row">النقدُ بعد 13 أسبوعاً</th><td class="mono"><bdi dir="ltr">{{ $money($was['end']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($then['end']) }}</bdi></td><td class="mono"><bdi dir="ltr">{{ $money($diff($was['end'], $then['end']), true) }}</bdi></td></tr>
        <tr><th scope="row">ينزل عن {{ $c['floor'] === null ? 'الصفر' : 'الحدّ' }}</th><td>{{ $fall($was) }}</td><td>{{ $fall($then) }}</td><td></td></tr>@endif
    </tbody></table></div>
    @if ($r['trial'] && $r['budget'])<p class="dfr-was">والموازنة: {{ \App\Support\Insights\Planning\Outlook::verdict(['year_end' => $r['trial']] + $r) }}.</p>@endif
    @if (! $r['trial'] && $r['state'] === 'ok')<p class="dfr-was">{{ $r['basis'] === 'books.profit' ? 'أثرُ التجربة على الربح لا يُحسب هنا. اختر الإيرادَ أو المصروفَ لترى أثرَها على نهاية السنة.' : 'لا توقعَ لنهاية السنة فتُحسب عليه التجربة.' }}</p>@endif
    @if (! $then && $c)<p class="dfr-was">أثرُها على النقد غيرُ متاح: {{ $c['reason'] }}.</p>@endif
    <form method="POST" action="{{ route('companyoutlook.trials.save') }}" class="sl-ask">@csrf @foreach ($keep + array_filter($x) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
        <label>احفظها باسم <input class="inp" name="name" maxlength="80" required value="{{ old('name') }}"></label><button class="btn">احفظ التجربة</button></form>
    @error('name')<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror
</div>
@endif
@if ($o['trials'])
<h4 class="dfr-h4">تجاربي</h4>
<ul class="olk-saved">@foreach ($o['trials'] as $t)<li><a href="{{ route('companyoutlook.index', $keep + array_filter($t['levers'])) }}#try">{{ $t['name'] }}</a><small>{{ implode('؛ ', $t['says']) }}</small>
    <form method="POST" action="{{ route('companyoutlook.trials.delete', ['id' => $t['id']]) }}">@csrf @method('DELETE')<input type="hidden" name="company" value="{{ $company }}"><button class="btn ghost sm" data-confirm="تُحذف تجربةُ «{{ $t['name'] }}»؟">احذف</button></form></li>@endforeach</ul>
@endif
@endif
</section>
