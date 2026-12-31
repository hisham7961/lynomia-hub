@use('App\Support\Platform\Modules\FieldMask')
{{-- تعبئة المنتجات: تعادل كمية الحركة كراتينَ حين يعرف الصنف تعبئته (carton_qty).
     عرضٌ إعلاميّ فقط — الكمية الأقل من كرتونة لا تُعيق الحركة، تظهر ككسر كرتونة. --}}
@php
    $mvItem = $row->item_id && hub_can(auth()->user(), 'stock', 'v')
        && ! FieldMask::hidden('stockmv', 'qty') && ! FieldMask::hidden('stock', 'cartonQty')
        ? hub_scope(\App\Models\StockItem::query(), 'stock')->find($row->item_id)
        : null;
    $mvPack = ($mvItem && (int) ($mvItem->carton_qty ?? 0) > 0)
        ? \App\Support\Assets\Items::pack((float) $row->qty, (int) $mvItem->carton_qty)
        : null;
@endphp
@if ($mvPack)
<section class="wq-crate"><h3>تعبئة الكراتين</h3>
    <div class="wq-boxes" aria-hidden="true">@for ($i = 0; $i < min(24, (int) $mvPack['cartons']); $i++)<i></i>@endfor @if ($mvPack['loose'] > 0)<i class="open"></i>@endif</div>
    <p><b>{{ $mvPack['cartons'] }}</b> كرتونة كاملة@if ($mvPack['loose'] > 0) و<b>{{ rtrim(rtrim(number_format($mvPack['loose'], 2), '0'), '.') }}</b> وحدة سائبة@endif، في الكرتونة {{ (int) $mvItem->carton_qty }} وحدة</p>
    <p class="wq-nil">كمية {{ rtrim(rtrim(number_format((float) $row->qty, 2), '0'), '.') }} من «{{ FieldMask::title('stock', $mvItem) }}» = {{ $mvPack['text'] }}.</p></section>
@endif
