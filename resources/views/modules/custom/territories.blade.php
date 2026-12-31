{{-- شجرة المنطقة وتغطيتها — من فوقها ومن تحتها ومن يغطيها الآن --}}
@use('App\Support\Platform\Modules\FieldMask')
@php
    $trParent = $row->parent_id ? \App\Models\Territory::whereNull('deleted_at')->find($row->parent_id) : null;
    // الفروعُ حقلُ «المنطقة الأم» عندها: إن حُجب فلا تُسرد
    $trKids = FieldMask::rows('territories', FieldMask::hidden('territories', 'parentId') ? collect()
        : hub_scope(\App\Models\Territory::whereNull('deleted_at')
            ->where('parent_id', $row->id), 'territories')->orderBy('name')->get(['id', 'name', 'kind']));
    $trSub = $row->subtreeIds();
    $trNoCover = FieldMask::hidden('terrassigns', ['territoryId', 'status', 'empId']);
    $trAssigns = FieldMask::rows('terrassigns', $trNoCover ? collect() : hub_scope(\App\Models\TerritoryAssignment::whereNull('deleted_at')
        ->whereIn('territory_id', $trSub)->where('status', 'ساري'), 'terrassigns')
        ->when(! FieldMask::hidden('terrassigns', 'dateStart'), fn ($q) => $q->orderBy('date_start'))->orderBy('id')->get());
    $trRepNames = hub_ref_labels('hr', $trAssigns->pluck('emp_id')->unique()->values()->all());
    $trHcps = hub_scope(\App\Models\Hcp::whereNull('deleted_at')->whereIn('territory_id', $trSub), 'hcps')->count();
    $trFacs = hub_scope(\App\Models\Facility::whereNull('deleted_at')->whereIn('territory_id', $trSub), 'facilities')->count();
@endphp
<section class="wq-box"><h4>موقعها في الشجرة</h4>
    <ul class="wq-kin">@if ($trParent)<li class="up"><a href="{{ route('m.show', ['territories', $trParent->id]) }}"><small>تتبع</small><b>{{ $trParent->name }}</b></a></li>@endif
        <li class="me"><span><small>{{ $row->kind ?: 'هذه المنطقة' }}</small><b>{{ $row->name }}</b></span></li>
        @foreach ($trKids as $k)<li><a href="{{ route('m.show', ['territories', $k->id]) }}"><small>{{ $k->kind ?: 'فرع' }}</small><b>{{ $k->name }}</b></a></li>@endforeach</ul>
    <dl class="wq-facts"><div><dt>مقدمو رعاية (مع الفروع)</dt><dd>{{ FieldMask::text('hcps', 'territoryId', $trHcps) }}</dd></div><div><dt>منشآت (مع الفروع)</dt><dd>{{ FieldMask::text('facilities', 'territoryId', $trFacs) }}</dd></div><div><dt>إسنادات سارية</dt><dd>{{ $trNoCover ? FieldMask::TEXT : $trAssigns->count() }}</dd></div></dl>
    <h4>من يغطيها الآن</h4><ul class="wq-ppl">@forelse ($trAssigns as $a)<li><a href="{{ route('m.show', ['terrassigns', $a->id]) }}">{{ $trRepNames[$a->emp_id] ?? '؟' }}</a><small>@if ($a->role){{ $a->role }}، @endif منذ {{ optional($a->date_start)->format('Y-m-d') }}@if ($a->territory_id !== $row->id) — في منطقةٍ فرعية@endif</small></li>
        @empty<li class="z">{{ $trNoCover ? FieldMask::TEXT : 'لا مندوبَ يغطيها — يُفتح الإسناد من وحدة «إسناد المناطق»، والنقلُ إنهاءُ إسنادٍ وفتحُ غيرِه لا تعديلُ التاريخ.' }}</li>@endforelse</ul></section>
