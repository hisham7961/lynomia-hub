@use('App\Support\Platform\Modules\FieldMask')
@php $hid = fn ($k) => FieldMask::hidden('purchases', $k); $sup = fn ($k) => FieldMask::hidden('suppliers', $k); @endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>أمر شراء {{ $p->doc_no }} — {{ setting('app.name', config('app.name')) }}</title>
<script src="{{ asset('js/actions.js') }}?v={{ config('hub.version') }}" defer></script>
<link href="{{ asset('css/fonts.css') }}?v={{ config('hub.version') }}" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:var(--font,Tajawal),sans-serif;color:#14171f;background:#e6e8ee;padding:20px;font-size:14px;line-height:1.75}
.bar{max-width:820px;margin:0 auto 14px;display:flex;gap:10px;justify-content:flex-end}
.btn{background:#0b0d12;color:#fff;border:0;border-radius:99px;padding:10px 20px;font-family:inherit;font-size:14px;font-weight:600;cursor:pointer;text-decoration:none}
.btn.ghost{background:#fff;color:#0b0d12}
.sub{color:#525a6b;font-size:13px}
table{width:100%;border-collapse:collapse;margin-bottom:20px}
th{padding:8px 10px;font-size:13px;font-weight:600;text-align:right;color:#525a6b;border-bottom:2px solid #14171f}
th:last-child,td:last-child{text-align:left}
td{padding:10px;border-bottom:1px solid #dfe2ea}
tr{break-inside:avoid}
.tot{display:flex;justify-content:flex-end}
.tot table{width:310px}
.tot td{border:0;padding:5px 10px}
.sign{display:grid;grid-template-columns:1fr 1fr;gap:40px;margin-top:56px;break-inside:avoid}
.sign div{border-top:1.5px solid #14171f;padding-top:8px;color:#525a6b;font-size:13px}
.page{max-width:820px;margin:auto;background:#fff;padding:40px 44px;box-shadow:0 18px 44px -26px rgba(0,0,0,.5);border-top:10px solid #b9761a}
.head{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;margin-bottom:22px}
.head h1{font-size:20px;font-weight:600}
.qno{text-align:left;border:2.5px solid #14171f;border-radius:14px;padding:10px 18px}.qno b{font-size:21px;font-weight:600;display:block}
.grid{display:grid;grid-template-columns:1fr 1fr;border-block:1.5px dashed #8b93a3;margin-bottom:22px}
.box{padding:14px 0}.box+.box{border-right:1.5px dashed #8b93a3;padding-right:22px}.box h3{font-size:13px;font-weight:500;color:#525a6b}
.tot .g td{font-weight:700;font-size:18px;border-top:2px solid #14171f;border-bottom:4px double #14171f}
@media (max-width:600px){.page{padding:22px 16px}.head{flex-wrap:wrap}.grid{grid-template-columns:1fr}.box+.box{border-right:0;padding-right:0;border-top:1.5px dashed #8b93a3}table{font-size:13px}th,td{padding:7px 5px;width:auto!important}}
@media print{body{background:#fff;padding:0}.page{box-shadow:none;max-width:none;padding:0}.bar{display:none}}
</style>
</head>
<body>
<div class="bar">
    <a class="btn ghost" href="{{ route('m.show', ['purchases', $p->id]) }}">→ رجوع</a>
    <button class="btn" data-print>طباعة / حفظ PDF</button>
</div>
<div class="page">
    <div class="head">
        <div>
            @if ($logo)<img src="{{ asset('storage/' . $logo) }}" alt="" style="height:46px;margin-bottom:8px">@endif
            <h1>{{ setting('app.company', setting('app.name', 'Lynomia')) }}</h1>
            <div class="sub">{{ setting('app.name', '') }}</div>
        </div>
        <div class="qno">
            <span class="sub">أمر شراء</span>
            <b>{{ $p->doc_no }}</b>
            <span class="sub">التاريخ: {{ $hid('date') ? FieldMask::TEXT : ($p->date ? $p->date->format('Y-m-d') : now()->toDateString()) }}</span><br>
            @if ($p->due || $hid('due'))<span class="sub">التسليم المتوقع: {{ $p->due?->format('Y-m-d') ?? FieldMask::TEXT }}</span>@endif
        </div>
    </div>

    <div class="grid">
        <div class="box">
            <h3>إلى المورد</h3>
            <b>{{ $hid('supplierId') || ($supplier && $sup('name')) ? FieldMask::TEXT : ($supplier?->name ?? '—') }}</b><br>
            @if ($supplier && $sup(['contact', 'email', 'phone']))<span class="sub">بيانات الاتصال: {{ FieldMask::TEXT }}</span><br>@endif
            @if ($supplier?->contact){{ $supplier->contact }}<br>@endif
            @if ($supplier?->email)<span dir="ltr">{{ $supplier->email }}</span><br>@endif
            @if ($supplier?->phone)<span dir="ltr">{{ $supplier->phone }}</span>@endif
        </div>
        <div class="box">
            <h3>تفاصيل</h3>
            الحالة: <b>{{ $hid('status') ? FieldMask::TEXT : ($p->status ?? 'مسودة') }}</b><br>
            <span class="sub">العملة: {{ $hid('currency') ? FieldMask::TEXT : ($p->currency ?? setting('app.currency', 'د.ك')) }}</span>
            @if ($supplier && ($supplier->terms || $sup('terms')))<br><span class="sub">شروط الدفع: {{ $supplier->terms ?? FieldMask::TEXT }}</span>@endif
        </div>
    </div>

    @php $showPrice = ! $hid('amount'); $showItems = ! $hid('items'); @endphp
    @if (count($items) && $showItems)
    <table>
        <thead><tr><th>البيان</th><th style="width:70px">الكمية</th>@if (! empty($showCartons))<th style="width:130px">الكراتين</th>@endif @if ($showPrice)<th style="width:110px">سعر الوحدة</th><th style="width:110px">الإجمالي</th>@endif</tr></thead>
        <tbody>
            @foreach ($items as $it)
                <tr>
                    <td>{{ $it['desc'] }}</td>
                    <td style="text-align:center">{{ $it['qty'] !== null ? rtrim(rtrim(number_format($it['qty'], 2), '0'), '.') : '—' }}</td>
                    @if (! empty($showCartons))
                        <td style="text-align:center">{{ $it['cartonText'] !== '' ? $it['cartonText'] : '—' }}@if (($it['per'] ?? null))<div style="font-size:12px;color:#525a6b">الكرتونة {{ $it['per'] }} وحدة</div>@endif</td>
                    @endif
                    @if ($showPrice)
                        <td>{{ \App\Support\Finance\Currency::price($it['price'], $p->currency, 3) }}</td>
                        <td>{{ $it['sum'] !== null ? number_format($it['sum'], 3) : '—' }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    <div class="tot"><table>
        @if (! $showItems)<tr><td>البنود</td><td>{{ FieldMask::TEXT }}</td></tr>@endif
        @if ($showItems && ! empty($showCartons) && ($totalCartons ?? 0) > 0)<tr><td>إجمالي الكراتين الكاملة</td><td>{{ $totalCartons }} كرتونة</td></tr>@endif
        <tr class="g"><td>الإجمالي</td><td>{{ $showPrice ? number_format((float) $p->amount, 3) . ' ' . ($p->currency ?? '') : FieldMask::TEXT }}</td></tr>
    </table></div>

    @if ($p->notes || $hid('notes'))<div class="box" style="margin-bottom:26px"><h3>ملاحظات</h3>{{ $p->notes ?? FieldMask::TEXT }}</div>@endif

    <div class="sign">
        <div>اعتماد {{ setting('app.company', setting('app.name', '')) }}</div>
        <div>استلام وموافقة المورد</div>
    </div>
</div>
</body>
</html>
