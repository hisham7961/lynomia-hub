{{-- تغطية الدورة الفعلية — تُقاس من الزيارات لا تُملأ --}}
@use('App\Support\Platform\Modules\FieldMask')
@php
    $cyCov = $row->coverage();
    $cyTerr = $row->territory_id ? \App\Models\Territory::whereNull('deleted_at')->find($row->territory_id) : null;
    // سردُ الزيارة تحت الدورة هو ربطُها بها، وترتيبُها تاريخُها: ما حُجب منهما لا يُسرد ولا يُرتَّب به
    $cyVisits = FieldMask::rows('visits', FieldMask::hidden('visits', 'cycleId') ? collect()
        : hub_scope(\App\Models\Visit::whereNull('deleted_at')->where('cycle_id', $row->id), 'visits')
            ->when(! FieldMask::hidden('visits', 'plannedDate'), fn ($q) => $q->orderByDesc('planned_date'))->orderByDesc('id')->limit(8)->get());
    $cyProds = hub_ref_labels('products', (array) $row->product_ids);
@endphp
<section class="wq-box"><h4>تغطية الدورة</h4>
    <div class="wq-win"><svg viewBox="0 0 120 70" role="img" aria-label="نسبة التغطية {{ $cyCov['pct'] !== null ? $cyCov['pct'] . '٪' : 'لم تُحسب' }}"><path d="M10 62a50 50 0 0 1 100 0" pathLength="100"/>@if ($cyCov['pct'] !== null)<path class="on" d="M10 62a50 50 0 0 1 100 0" pathLength="100" stroke-dasharray="{{ min(100, $cyCov['pct']) }} 200"/>@endif</svg><b>{{ $cyCov['pct'] !== null ? $cyCov['pct'] . '%' : '—' }}</b><span>{{ match (true) {
        $cyCov['done'] === null => 'عدد الزيارات المنجزة محجوب عن دورك',
        $cyCov['target'] === null => $cyCov['done'] . ' زيارة تمّت، والهدف محجوب عن دورك',
        $cyCov['pct'] !== null => $cyCov['done'] . ' زيارة تمّت من ' . $cyCov['target'],
        default => $cyCov['done'] . ' زيارة تمّت، حدّد الهدف لتُحسب',
    } }}</span></div>
    <dl class="wq-facts">@if ($cyTerr)<div><dt>المنطقة</dt><dd><a href="{{ route('m.show', ['territories', $cyTerr->id]) }}">{{ $cyTerr->name }}</a></dd></div>@endif @if ($cyProds)<div><dt>منتجات الحملة</dt><dd>{{ implode('، ', (array) $cyProds) }}</dd></div>@endif</dl>
    @if ($cyVisits->isNotEmpty())<h4>زيارات الدورة <small>{{ $cyVisits->count() }}</small></h4>
    <ul class="wq-due">@foreach ($cyVisits as $vz)<li><time><b>{{ optional($vz->planned_date)->format('m-d') ?: '—' }}</b><small>{{ optional($vz->planned_date)->format('Y') }}</small></time><div><a href="{{ route('m.show', ['visits', $vz->id]) }}">{{ \Illuminate\Support\Str::limit(FieldMask::title('visits', $vz), 36) }}</a><small>{{ $vz->kind }}</small></div><span class="bdg {{ hub_tone($vz->status) }}">{{ $vz->status }}</span></li>@endforeach</ul>@endif</section>
