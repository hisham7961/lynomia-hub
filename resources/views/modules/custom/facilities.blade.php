{{-- الموقع الجغرافي ومن يعمل هنا — بطاقة المنشأة قبل جدول الحقول --}}
@use('App\Support\Platform\Modules\FieldMask')
@php
    $fcHasGeo = $row->lat !== null && $row->lng !== null;
    $fcHcps = FieldMask::rows('hcps', FieldMask::hidden('hcps', 'facilityIds') ? collect()
        : hub_scope(\App\Models\Hcp::whereNull('deleted_at')
            ->whereJsonContains('facility_ids', $row->id), 'hcps')->orderBy('name')->get(['id', 'name', 'specialty']));
@endphp
<section class="wq-geo"><span class="wq-pin {{ $fcHasGeo ? 'on' : '' }}" aria-hidden="true"><i></i></span><div><h3>الموقع والنطاق</h3>
    @if ($fcHasGeo)
        <p><bdi class="mono">{{ rtrim(rtrim(number_format((float) $row->lat, 7), '0'), '.') }}, {{ rtrim(rtrim(number_format((float) $row->lng, 7), '0'), '.') }}</bdi>@if ($row->radius_m)، نطاق {{ number_format((int) $row->radius_m) }} م@endif</p>
        {{-- مصدرُ الخريطة إعدادٌ واحد (maps.tiles) — رابطٌ خارجيّ أو خريطةٌ خاصّة أو لا خرائط --}}
        @include('partials.map_point', ['lat' => $row->lat, 'lng' => $row->lng, 'label' => 'افتح على الخريطة'])
        @unless ($row->radius_m || FieldMask::hidden('facilities', 'radiusM'))<p class="wq-nil">بلا نطاق وصول — زيارات هذه المنشأة لن تُصنَّف «داخل/خارج الموقع» حتى يُحدَّد.</p>@endunless
    @else<p class="wq-nil">{{ FieldMask::text('facilities', ['lat', 'lng'], 'لا إحداثيات بعد — من خرائط الهاتف: ضغطةٌ مطوّلة على المنشأة تعطي خطَّي العرض والطول.') }}</p>@endif
    @if ($fcHcps->isNotEmpty())<h4>يعمل هنا {{ $fcHcps->count() }}</h4><ul class="wq-ppl">@foreach ($fcHcps as $h)<li><a href="{{ route('m.show', ['hcps', $h->id]) }}">{{ FieldMask::title('hcps', $h) }}</a>@if ($h->specialty)<small>{{ $h->specialty }}</small>@endif</li>@endforeach</ul>@endif</div></section>
