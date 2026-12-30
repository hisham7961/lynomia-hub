{{-- بطاقة الزيارة: من زُرناه وأين ومنتجاتٌ عُرِضت وموقعٌ إن أُذن به --}}
@use('App\Support\Platform\Modules\FieldMask')
@php
    $viHcp = $row->hcp_id ? \App\Models\Hcp::whereNull('deleted_at')->find($row->hcp_id) : null;
    FieldMask::rows('hcps', $viHcp);
    $viFac = $row->facility_id ? \App\Models\Facility::whereNull('deleted_at')->find($row->facility_id) : null;
    $viProds = hub_ref_labels('products', (array) $row->product_ids);
    $viCoords = null;
    if ($row->geo && preg_match('/(-?\d+\.?\d*)\s*,\s*(-?\d+\.?\d*)/', (string) $row->geo, $m)) {
        $viCoords = [$m[1], $m[2]];
    }
@endphp
<section class="wq-slipv"><div class="wq-stub"><b>{{ FieldMask::text('visits', 'status', $row->status) }}</b>@if ($row->kind)<small>{{ $row->kind }}</small>@endif</div>
    <div><h3>بطاقة الزيارة</h3><dl class="wq-facts">
        @if ($viHcp)<div><dt>من زُرناه</dt><dd><a href="{{ route('m.show', ['hcps', $viHcp->id]) }}">{{ FieldMask::title('hcps', $viHcp) }}</a>@if ($viHcp->specialty) <small>{{ $viHcp->specialty }}</small>@endif</dd></div>@endif
        @if ($viFac)<div><dt>أين</dt><dd><a href="{{ route('m.show', ['facilities', $viFac->id]) }}">{{ FieldMask::title('facilities', $viFac) }}</a></dd></div>@endif
        @if ($viProds)<div><dt>منتجات عُرِضت</dt><dd>{{ implode('، ', (array) $viProds) }}</dd></div>@endif</dl>
    @if ($viCoords)
        {{-- مصدرُ الخريطة إعدادٌ واحد (maps.tiles) — رابطٌ خارجيّ أو خريطةٌ خاصّة أو لا خرائط --}}
        <div class="wq-do">@include('partials.map_point', ['lat' => $viCoords[0], 'lng' => $viCoords[1], 'label' => 'موقع التنفيذ'])<span class="sub">التُقط بموافقتك لحظةَ التنفيذ فقط — لا تتبّعَ بعدها.</span></div>
    @endif</div></section>
