@extends('layouts.app')
@section('title', 'موازنة ' . $bases[$basis])
@section('content')
@php $on = fn (string $d) => new \Illuminate\Support\HtmlString('<bdi dir="ltr">' . e($d) . '</bdi>'); $dated = fn (string $t) => new \Illuminate\Support\HtmlString(preg_replace('/\d{4}-\d{2}(-\d{2})?/', '<bdi dir="ltr">$0</bdi>', e($t))); $money = fn (?string $v, bool $sign = false) => $v === null ? '—' : \App\Support\Money\Money::group($v, $sign);
    $currency = $track->currency ?? \App\Support\Money\CurrencyCode::iso($budget?->currency); $cur = $currency ? \App\Support\Money\CurrencyCode::label($currency) : '';
    $scale = $currency ? \App\Support\Money\CurrencyCode::decimals($currency) : 3; $plain = fn ($v) => $v === null ? '' : (string) \Brick\Math\BigDecimal::of((string) $v)->toScale($scale, \Brick\Math\RoundingMode::HalfUp);
    $q = fn ($v) => $v === null ? '' : (string) \Brick\Math\BigDecimal::of((string) $v)->strippedOfTrailingZeros();
    $months = \App\Support\Metrics\Planning\BudgetPlan::months($year); $keep = ['company' => $company, 'basis' => $basis, 'year' => $year];
    $count = $basis === \App\Support\Metrics\Planning\Basis::SALES; $sum = fn (array $x) => $x === [] ? null : \App\Support\Metrics\Planning\BudgetPlan::total($x);
    $in = array_column($reading['months'] ?? [], null, 'month'); $waiting = $open?->state === \App\Models\BudgetVersion::SUBMITTED; $approved = $versions->isNotEmpty(); @endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">🧭</span><div><h2>موازنة {{ $bases[$basis] }}</h2><p>{{ \App\Support\Metrics\Planning\Basis::ALL[$basis][1] }}</p></div>
    <div class="spacer"></div><a class="btn ghost sm" href="{{ route('companyoutlook.index', ['company' => $company, 'basis' => $basis]) }}">إلى أين نتجه</a>
</div>
<form method="GET" action="{{ route('companyoutlook.budget') }}" class="sl-ask" aria-label="اختيار الموازنة">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label>
    <label>الرقم <select class="inp" name="basis" data-submit-on-change>@foreach ($bases as $k => $n)<option value="{{ $k }}" @selected($k === $basis)>{{ $n }}</option>@endforeach</select></label>
    <label>السنة <select class="inp" name="year" data-submit-on-change>@php $now = \App\Support\Metrics\Planning\BudgetPlan::yearOf(now()->toDateString()); @endphp @foreach ([12, 0, -12, -24] as $by)@php $y = \App\Support\Metrics\Planning\History::shift($now, $by); @endphp<option value="{{ $y }}" @selected($y === $year)>{{ str_ends_with($y, '-01') ? substr($y, 0, 4) : 'تبدأ ' . $y }}</option>@endforeach</select></label>
    <button class="btn">عرض</button>
</form>
@foreach ($errors->all() as $m)<p class="sl-note bad" role="alert">{{ $m }}</p>@endforeach
@if (! $track->isOk())<p class="sl-note bad">ما حصل فعلاً غيرُ متاح: {{ $track->reason }}.</p>@endif

{{-- ١: ما ينتظر قراراً --}}
@if ($open && $waiting)
<section class="sl-next" aria-labelledby="olk-b1"><h3 id="olk-b1">النسخة {{ $open->number }} تنتظر الاعتماد</h3>
    <p class="sub">كتبها {{ $people[$open->created_by] ?? 'حسابٌ حُذف' }}، وأرسلها {{ $people[$open->submitted_by] ?? 'حسابٌ حُذف' }} في {{ $on($open->submitted_at->toDateString()) }}. المجموع <bdi dir="ltr">{{ $money($sum($rows)) }}</bdi> {{ $cur }}@if ($approved)، والنافذةُ اليوم <bdi dir="ltr">{{ $money($reading['plan'] ?? null) }}</bdi>. تسري من الشهر الذي تُعتمد فيه، وما قبله يبقى كما كان@endif.</p>
    @if ($open->note)<p>{{ $open->note }}</p>@endif
    @if ($no_decide === null)
    <form method="POST" action="{{ route('companyoutlook.budget.decide') }}" class="olk-decide">@csrf @foreach ($keep + ['seen' => $seen] as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach<button class="btn p">اعتمد هذه الأرقام</button></form>
    <details class="sl-no"><summary class="btn ghost">أعِدها إلى كاتبها</summary><form method="POST" action="{{ route('companyoutlook.budget.decide') }}">@csrf @foreach ($keep + ['do' => 'return', 'seen' => $seen] as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach<label>ما الذي يُصلَح؟ <input class="inp" name="why" maxlength="300" required></label><button class="btn">أعِدها</button></form></details>
    @else<p class="sl-note">{{ $no_decide }}.</p>@endif
</section>
@endif
@if ($reading['closed'] ?? null)<p class="sl-note bad">{{ $dated($reading['closed']) }}. تعود نافذةً باعتماد نسخةٍ جديدة، أو بتغيير حالها في «الميزانيات».</p>@endif
@if ($open && $open->returned_why && ! $waiting)<p class="sl-note bad">أُعيدت هذه النسخة: {{ $open->returned_why }}</p>@endif

{{-- ٢: الشهور --}}
<section class="sl-change olk" aria-labelledby="olk-b2"><h3 id="olk-b2">{{ $open ? 'النسخة ' . $open->number . '، ' . \App\Models\BudgetVersion::STATES[$open->state] : ($approved ? (($reading['closed'] ?? null) ? 'المعتمدة' : 'النافذة اليوم') : 'لا موازنةَ بعد') }}</h3>
@if ($may_write && $track->isOk())
    @if (! $approved && ! $open)<p class="sub">اكتب مبلغَ كلِّ شهر، أو وزّع مجموعَ السنة ثم عدّل.</p>@elseif ($approved && ! $open)<p class="sub">المعتمدةُ لا تُعدَّل. ما تكتبه هنا نسخةٌ جديدةٌ تسري من شهر اعتمادها.</p>@elseif ($waiting)<p class="sub">تعديلُها يُسقط الإرسال، فتُرسل من جديد.</p>@endif
    <form method="GET" action="{{ route('companyoutlook.budget') }}" class="sl-ask">@foreach ($keep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
        <label>مجموعُ السنة ({{ $cur }}) <input class="inp" name="total" inputmode="decimal" dir="ltr" required value="{{ is_string(request('total')) ? request('total') : '' }}"></label>
        <label>التوزيع <select class="inp" name="how"><option value="even">بالتساوي</option><option value="last_year" @selected(request('how') === 'last_year')>كما توزّع العامُ الماضي</option></select></label><button class="btn">وزّع على الشهور</button></form>
    @if ($spread_bad)<p class="sl-note bad" role="alert">{{ $spread_bad }}</p>@elseif ($spread)<p class="sl-note">وُزّع المجموعُ في الجدول ولم يُحفظ بعد.</p>@endif
    <form method="POST" action="{{ route('companyoutlook.budget.save') }}">@csrf @foreach ($keep + ['seen' => $seen] as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    <div class="tblwrap"><table class="tbl olk-tbl olk-edit"><thead><tr><th scope="col">الشهر</th><th scope="col">الموازنة ({{ $cur }})</th>@if ($count)<th scope="col">القطع <small>اختياريّ</small></th>@endif<th scope="col">ما حصل</th></tr></thead><tbody>
        @foreach ($months as $m)<tr><th scope="row">{{ $on($m) }}</th><td><input class="inp" name="months[{{ $m }}][amount]" inputmode="decimal" dir="ltr" required aria-label="موازنة {{ $m }}" value="{{ old("months.{$m}.amount", $spread ? $spread[$m]['amount'] : $plain($rows[$m]['amount'] ?? null)) }}"></td>
            @if ($count)<td><input class="inp" name="months[{{ $m }}][quantity]" inputmode="decimal" dir="ltr" aria-label="قطع {{ $m }}" value="{{ old("months.{$m}.quantity", $q($rows[$m]['quantity'] ?? null)) }}"></td>@endif
            <td class="mono"><bdi dir="ltr">{{ ($in[$m]['state'] ?? 'ahead') === 'ahead' ? '' : $money($in[$m]['actual']) }}</bdi></td></tr>@endforeach
    </tbody>@if ($rows)<tfoot><tr><th scope="row">المحفوظ</th><td class="mono" colspan="{{ $count ? 3 : 2 }}"><bdi dir="ltr">{{ $money($sum($rows)) }}</bdi></td></tr></tfoot>@endif</table></div>
    <div class="sl-ask"><label class="wide">على ماذا بُنيت؟ <input class="inp" name="note" maxlength="300" value="{{ old('note', $open?->note) }}"></label><button class="btn {{ $open && ! $waiting ? '' : 'p' }}">احفظ المسودة</button></div></form>
    @if ($open && ! $waiting)<form method="POST" action="{{ route('companyoutlook.budget.submit') }}" class="olk-decide">@csrf @foreach ($keep + ['seen' => $seen] as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach<button class="btn p">أرسل المحفوظَ للاعتماد</button></form>@endif
@elseif ($rows)
    <div class="tblwrap"><table class="tbl olk-tbl"><thead><tr><th scope="col">الشهر</th><th scope="col">الموازنة ({{ $cur }})</th>@if ($count)<th scope="col">القطع</th>@endif<th scope="col">ما حصل</th></tr></thead><tbody>
        @foreach ($months as $m)<tr><th scope="row">{{ $on($m) }}</th><td class="mono"><bdi dir="ltr">{{ $money(isset($rows[$m]) ? $plain($rows[$m]['amount']) : null) }}</bdi></td>@if ($count)<td class="mono"><bdi dir="ltr">{{ $q($rows[$m]['quantity'] ?? null) ?: '—' }}</bdi></td>@endif
            <td class="mono"><bdi dir="ltr">{{ ($in[$m]['state'] ?? 'ahead') === 'ahead' ? '' : $money($in[$m]['actual']) }}</bdi></td></tr>@endforeach
    </tbody><tfoot><tr><th scope="row">المجموع</th><td class="mono" colspan="{{ $count ? 3 : 2 }}"><bdi dir="ltr">{{ $money($sum($rows)) }}</bdi></td></tr></tfoot></table></div>
@else<p class="sub">لم يكتبها أحدٌ بعد. تكتبها من يملك إضافةَ الميزانيات وتعديلَها.</p>
@endif
</section>

@if ($approved)
<section class="sl-src" aria-labelledby="olk-b3"><h3 id="olk-b3">النسخُ المعتمدة</h3>
    <dl>@foreach ($versions as $v)<div><dt>النسخة {{ $v->number }}</dt><dd>تسري من {{ $on($v->holds_from->format('Y-m')) }}. كتبها {{ $people[$v->created_by] ?? 'حسابٌ حُذف' }}، واعتمدها {{ $people[$v->decided_by] ?? 'حسابٌ حُذف' }} في {{ $on($v->decided_at->toDateString()) }}. مجموعُها <bdi dir="ltr">{{ $money($sum($version_rows[$v->id] ?? [])) }}</bdi>.@if ($v->note) {{ $v->note }}@endif</dd></div>@endforeach</dl></section>
@endif
@endsection
