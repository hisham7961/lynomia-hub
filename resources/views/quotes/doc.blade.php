@use('App\Support\Platform\Modules\FieldMask')
@php $hid = fn ($k) => FieldMask::hidden('quotes', $k); $who = fn ($k) => $client && FieldMask::hidden('clients', $k); @endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>عرض سعر {{ $q->doc_no }} — {{ setting('app.name', config('app.name')) }}</title>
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
.page{max-width:820px;margin:auto;background:#fff;border-radius:4px 34px 4px 4px;padding:0 44px 44px;box-shadow:0 18px 44px -26px rgba(0,0,0,.5);overflow:hidden}
.head{display:flex;justify-content:space-between;align-items:flex-end;gap:14px;background:#0b0d12;color:#fff;margin:0 -44px 26px;padding:34px 44px 28px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.head h1{font-size:23px;font-weight:600}.head .sub{color:#c3c8d4}.head img{background:#fff;border-radius:8px;padding:4px}
.qno{text-align:left}.qno b{font-size:25px;font-weight:600;display:block;color:#d2ff3a}
.grid{display:grid;grid-template-columns:1.6fr 1fr;gap:26px;margin-bottom:26px}
.box h3{font-size:13px;font-weight:500;color:#525a6b;margin-bottom:2px}.box b{font-size:17px;font-weight:600}
.tot .g td{font-weight:700;font-size:19px;background:#d2ff3a;color:#0b0d12;padding:12px 14px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.terms{border-right:4px solid #14171f;padding:4px 16px;margin-bottom:26px;white-space:pre-wrap;font-size:13px}
@media (max-width:600px){.page{padding:0 18px 26px}.head{margin:0 -18px 20px;padding:24px 18px}.grid{grid-template-columns:1fr}table{font-size:13px}th,td{padding:7px 5px;width:auto!important}}
@media print{body{background:#fff;padding:0}.page{box-shadow:none;border-radius:0;max-width:none}.bar{display:none}}
</style>
</head>
<body>
<div class="bar">
    <a class="btn ghost" href="{{ route('m.show', ['quotes', $q->id]) }}">→ رجوع</a>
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
            <span class="sub">عرض سعر</span>
            <b>{{ $q->doc_no }}</b>
            <span class="sub">التاريخ: {{ $hid('date') ? FieldMask::TEXT : ($q->date ? substr($q->date, 0, 10) : now()->toDateString()) }}</span><br>
            @if ($q->valid || $hid('valid'))<span class="sub">صالح حتى: {{ $q->valid ? substr($q->valid, 0, 10) : FieldMask::TEXT }}</span>@endif
        </div>
    </div>

    <div class="grid">
        <div class="box">
            <h3>مقدم إلى</h3>
            <b>{{ $hid('clientId') || $who('name') ? FieldMask::TEXT : ($client?->name ?? '—') }}</b><br>
            @if ($who(['contact', 'email', 'phone']))<span class="sub">بيانات الاتصال: {{ FieldMask::TEXT }}</span><br>@endif
            @if ($client?->contact){{ $client->contact }}<br>@endif
            @if ($client?->email)<span dir="ltr">{{ $client->email }}</span><br>@endif
            @if ($client?->phone)<span dir="ltr">{{ $client->phone }}</span>@endif
        </div>
        <div class="box">
            <h3>حالة العرض</h3>
            <b>{{ $hid('status') ? FieldMask::TEXT : ($q->status ?? 'مسودة') }}</b><br>
            <span class="sub">العملة: {{ $hid('currency') ? FieldMask::TEXT : ($q->currency ?? setting('app.currency', 'د.ك')) }}</span>
        </div>
    </div>

    {{-- **وقفلُ حقل البنود يسري هنا كما يسري على الشاشة**: `$hideItems` كان
         يُحسب في `QuoteController` ويُمرَّر إلى هذه الورقة **ولا يُقرأ** سطراً
         واحداً — فمن حُجبت عنه البنودُ في القائمة يقرؤها كاملةً في المستند
         الذي يُطبَع ويُرسَل ويُؤرشَف. حسابٌ بلا قارئٍ ليس حراسةً بل قناعةٌ بها. --}}
    @if ($hideItems ?? false)
        <div style="border:1px dashed #bbb;border-radius:8px;padding:14px;text-align:center;color:#525a6b;margin-bottom:14px">
            ••• بنودُ العرض محجوبةٌ عن دورك •••
        </div>
    @endif
    @if (! ($hideItems ?? false) && count($items))
    <table>
        <thead><tr><th>البيان</th><th style="width:70px">الكمية</th>@if (! empty($showCartons))<th style="width:130px">الكراتين</th>@endif<th style="width:110px">سعر الوحدة</th><th style="width:110px">الإجمالي</th></tr></thead>
        <tbody>
            @foreach ($items as $it)
                <tr>
                    <td>{{ $it['desc'] }}</td>
                    <td style="text-align:center">{{ $it['qty'] !== null ? rtrim(rtrim(number_format($it['qty'], 2), '0'), '.') : '—' }}</td>
                    @if (! empty($showCartons))
                        <td style="text-align:center">{{ $it['cartonText'] !== '' ? $it['cartonText'] : '—' }}@if (($it['per'] ?? null))<div style="font-size:12px;color:#525a6b">الكرتونة {{ $it['per'] }} وحدة</div>@endif</td>
                    @endif
                    <td>{{ ($hideTotal ?? false) ? '•••' : \App\Support\Finance\Currency::price($it['price'], $q->currency, 3) }}</td>
                    <td>{{ ($hideTotal ?? false) ? '•••' : ($it['sum'] !== null ? number_format($it['sum'], 3) : '—') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    <div class="tot"><table>
        @if (! ($hideItems ?? false) && ! empty($showCartons) && ($totalCartons ?? 0) > 0)<tr><td>إجمالي الكراتين الكاملة</td><td>{{ $totalCartons }} كرتونة</td></tr>@endif
        {{-- الصافيُّ المخزَّن بعد الخصم؛ فيُعرَض «قبل الخصم» = صافٍ + خصم كي يتصالح
             المستند: (صافٍ قبل الخصم) − خصم + ضريبة = المستحق (كما في Proposal). --}}
        @if ($q->amount !== null || $hid('amount'))<tr><td>الإجمالي قبل الضريبة</td><td>{{ ($hideTotal ?? false) || $hid(['amount', 'discount']) ? '•••' : number_format((float) $q->amount + (float) $q->discount, 3) }}</td></tr>@endif
        @if ((float) $q->discount > 0 || $hid('discount'))<tr><td>الخصم</td><td>{{ ($hideTotal ?? false) || $hid('discount') ? '•••' : '−' . number_format((float) $q->discount, 3) }}</td></tr>@endif
        @if ($q->tax || $hid('tax'))<tr><td>الضريبة</td><td>{{ ($hideTotal ?? false) || $hid('tax') ? '•••' : number_format((float) $q->tax, 3) }}</td></tr>@endif
        <tr class="g"><td>الإجمالي المستحق</td><td>{{ ($hideTotal ?? false) ? '••• محجوب' : number_format((float) $q->total, 3) }} {{ ($hideTotal ?? false) ? '' : ($q->currency ?? '') }}</td></tr>
    </table></div>

    @if ($q->terms || $hid('terms'))<div class="terms"><b>الشروط والأحكام:</b>
{{ $q->terms ?: FieldMask::TEXT }}</div>@endif

    <div class="sign">
        <div>اعتماد العميل (الاسم والتوقيع والتاريخ)</div>
        <div>{{ setting('app.company', setting('app.name', '')) }} (الختم والتوقيع)</div>
    </div>
</div>
</body>
</html>
