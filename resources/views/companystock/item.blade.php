@extends('layouts.app')
@section('title', $i['name'])
@section('content')
@php $n = fn (?string $v) => $v === null ? 'غيرُ معلوم' : \App\Support\Money\Money::group($v); $abc = \App\Support\Metrics\Commerce\AbcRanking::CLASSES;
    $from = ['item' => 'من ' . $i['lead_orders'] . ' أوامرِ شراءٍ لهذا الصنف وصلت كاملة', 'vendor' => 'من ' . $i['lead_orders'] . ' أوامرِ شراءٍ من مورّده الأخير وصلت كاملة', 'setting' => 'من الإعدادات'][$i['lead_from'] ?? ''] ?? null;
    $sales = $i['sold_in'] === null ? null : route('companysales.evidence', ['company' => $company, 'metric' => 'sales.confirmed', 'from' => $i['sold_in']['from'], 'to' => $i['sold_in']['to'], 'by' => 'product', 'group' => $i['key']]); @endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">📦</span><div><h2>{{ $i['name'] }}</h2><p>{{ $companyName }}، {{ \App\Support\Metrics\Commerce\StockBook::STATES[$i['state']] }}@if (($i['class'] ?? '-') !== '-')، فئة {{ $abc[$i['class']] }} في المبيعات@endif</p></div>
    <div class="spacer"></div><a class="btn ghost sm" href="{{ route('companystock.index', ['company' => $company]) }}">العودة إلى المخزون</a>
</div>
<section class="sl-change" aria-labelledby="sk-h1">
    <h3 id="sk-h1">@if ($i['cover'] === null) متى ينفد: غيرُ معلوم @elseif ($i['cover'] === 0) لا رصيدَ متاحاً الآن @else ينفد نحو {{ $i['runs_out'] }} @endif</h3>
    <p class="sl-fig">@if ($i['cover'] !== null)<bdi>{{ \App\Support\Platform\Counted::of((int) $i['cover'], 'day') }}</bdi> <small>يكفيها المتاح</small>@else<span class="nil">{{ $i['why'] ?? 'لا بيعَ في آخر 90 يوماً' }}</span>@endif</p>
    <p class="sl-note">@if ($i['suggest_from'] === 'minimum')اطلب نحو <b>{{ $n($i['suggest']) }}@if ($i['unit']) {{ $i['unit'] }}@endif</b>: ليبلغ المتاحُ وما في الطريق الحدَّ الأدنى المكتوب ({{ $n($i['minimum']) }}).@elseif ($i['suggest'] !== null)اطلب نحو <b>{{ $n($i['suggest']) }}@if ($i['unit']) {{ $i['unit'] }}@endif</b>: تكفي مهلةَ التوريد ({{ \App\Support\Platform\Counted::of((int) $i['lead'], 'day') }}) و{{ \App\Support\Platform\Counted::of((int) $i['policy']['safety'], 'day') }} احتياطاً و{{ \App\Support\Platform\Counted::of((int) $i['policy']['order'], 'day') }} بعدها، بعد طرح المتاح وما في الطريق.@else لا كميّةَ مقترحة: {{ $i['suggest_why'] }}.@endif</p>
    <dl class="sl-counts">
        <div><dt>في المواقع الداخلية@if ($i['unit']) <small>{{ $i['unit'] }}</small>@endif</dt><dd>{{ $n($i['on_hand']) }}</dd></div>
        <div><dt>محجوزٌ منها</dt><dd>{{ $n($i['reserved']) }}</dd></div>
        <div><dt>بيع في {{ $i['rate_days'] ?? \App\Support\Metrics\Commerce\StockBook::RATE_DAYS }} يوماً</dt><dd>@if ($sales && $i['sold'] !== null && $i['sold'] !== '0')<a href="{{ $sales }}" title="أوامرُ البيع خلف هذا الرقم">{{ $n($i['sold']) }}</a>@else{{ $i['sold'] ?? ($i['state'] === 'idle' ? '0' : 'غيرُ معلوم') }}@endif</dd></div>
        <div><dt>البيعُ اليوميّ</dt><dd>{{ $i['rate'] === null ? '—' : $n($i['rate']) }}</dd></div>
        <div><dt>طُلب ولم يصل</dt><dd>{{ $n($i['incoming']) }}</dd></div>
        <div><dt>مهلةُ التوريد المخطَّطة @if ($from)<small>{{ $from }}</small>@endif</dt><dd>{{ $i['lead'] === null ? 'غيرُ معلومة' : \App\Support\Platform\Counted::of((int) $i['lead'], 'day') }}</dd></div>
        <div><dt>الحدُّ الأدنى <small>يكتبه إنسان</small></dt><dd>{{ $i['minimum'] === null ? 'لم يُكتب' : $n($i['minimum']) }}</dd></div>
    </dl>
    @if ($canMinimum)<form method="POST" action="{{ route('companystock.minimum') }}" class="sl-ask">@csrf<input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="item" value="{{ $i['key'] }}">
        <label>الحدُّ الأدنى@if ($i['unit']) ({{ $i['unit'] }})@endif <input class="inp" name="minimum" inputmode="decimal" maxlength="17" value="{{ old('minimum', $i['minimum']) }}" placeholder="بلا حدّ" @error('minimum') aria-invalid="true" aria-describedby="sk-min" @enderror></label><button class="btn">حفظ الحدّ</button>
        @error('minimum')<p class="sl-note bad" id="sk-min">{{ $message }}</p>@enderror</form>@endif
    <p class="sub">{{ \App\Support\Metrics\Commerce\StockBook::UNITS }}@unless ($i['unit']) ووحدةُ هذا الصنف لم يذكرها المصدر.@endunless {{ \App\Support\Metrics\Commerce\Coverage::RETURNS }}</p>
</section>
<section class="sl-why" aria-labelledby="sk-h2"><h3 id="sk-h2">أوامرُ الشراء التي لم تصل كاملة</h3>
@if ($i['purchases']['state'] !== 'ok')<p class="sl-note bad">{{ $i['purchases']['reason'] }}.</p>
@elseif (! $i['records']['purchases'])<p class="sub">لا أمرَ شراءٍ مؤكّداً ينتظر الوصول.</p>
@else
    @if ($i['dead'])<p class="sub">منها {{ $n($i['dead']) }} فات موعدُها بأكثرَ من {{ \App\Support\Metrics\Commerce\StockBook::DEAD_DAYS }} يوماً: لا يُعوَّل عليها في الحساب، ويحسن إغلاقُها في أودو أو متابعتُها.</p>@endif
    <div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">أوامر شراء لم تصل كاملة</caption><thead><tr><th scope="col">الأمر</th>@if ($i['records']['vendors'])<th scope="col">المورّد</th>@endif<th scope="col">يومُ الطلب</th><th scope="col">الموعد المخطَّط</th><th scope="col">المطلوب</th><th scope="col">وصل منه</th></tr></thead>
        <tbody>@foreach ($i['records']['purchases'] as $p)<tr><th scope="row"><bdi>{{ $p['name'] }}</bdi></th>@if ($i['records']['vendors'])<td>{{ $p['vendor'] ?? '—' }}</td>@endif<td class="mono">{{ $p['day'] }}</td><td class="mono">{{ $p['planned'] ?? '—' }}</td><td class="mono">{{ $n($p['quantity']) }}@if ($p['unit']) <small>{{ $p['unit'] }}</small>@endif</td><td class="mono">{{ $n($p['received']) }}</td></tr>@endforeach</tbody></table></div>
@endif
</section>
<section class="sl-why" aria-labelledby="sk-h3"><h3 id="sk-h3">أين هو</h3>
@if (! $i['records']['levels'])<p class="sub">لا صفَّ رصيدٍ له في المصدر، وهو صنفٌ مخزنيّ: رصيدُه صفر.</p>
@else<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">الرصيد في كلِّ موقع</caption><thead><tr><th scope="col">الموقع</th><th scope="col">الكميّة</th><th scope="col">المحجوز</th></tr></thead>
    <tbody>@foreach ($i['records']['levels'] as $l)<tr><th scope="row">{{ $l['location'] ?? 'موقعٌ بلا اسم' }}</th><td class="mono">{{ $n($l['quantity']) }}</td><td class="mono">{{ $n($l['reserved']) }}</td></tr>@endforeach</tbody></table></div>@endif
</section>
@endsection
