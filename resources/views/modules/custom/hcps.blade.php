{{-- بطاقة الميدان لمقدم الرعاية: أين يعمل، ومن يغطيه — قبل جدول الحقول --}}
@use('App\Support\Platform\Modules\FieldMask')
@php
    $hcFacs = $row->facilities();
    $hcTerr = $row->territory_id ? \App\Models\Territory::whereNull('deleted_at')->find($row->territory_id) : null;
    // التغطيةُ إسنادٌ ساري في منطقته: من حُجب عنه أحدُ أطرافه لا يُسرد له المندوبون
    $hcReps = $hcTerr && ! FieldMask::hidden('terrassigns', ['territoryId', 'status', 'empId'])
        ? hub_scope(\App\Models\TerritoryAssignment::whereNull('deleted_at')
            ->where('territory_id', $hcTerr->id)->where('status', 'ساري'), 'terrassigns')
            ->when(! FieldMask::hidden('terrassigns', 'dateStart'), fn ($q) => $q->orderBy('date_start'))->orderBy('id')->get()
        : collect();
    FieldMask::rows('terrassigns', $hcReps);
    $hcRepNames = hub_ref_labels('hr', $hcReps->pluck('emp_id')->all());
@endphp
<section class="wq-geo"><span class="wq-pin {{ $hcTerr ? 'on' : '' }}" aria-hidden="true"><i></i></span><div><h3>بطاقة الميدان</h3>
    <p>@if ($hcTerr)في منطقة <a href="{{ route('m.show', ['territories', $hcTerr->id]) }}">{{ $hcTerr->name }}</a>@else {{ FieldMask::text('hcps', 'territoryId', 'بلا منطقة — أسندها ليدخل خطط الزيارات') }} @endif</p>
    <h4>أين يعمل</h4><ul class="wq-ppl">@forelse ($hcFacs as $f)<li><a href="{{ route('m.show', ['facilities', $f->id]) }}">{{ $f->name }}</a></li>@empty<li class="z">{{ FieldMask::text('hcps', 'facilityIds', 'لا منشآت مربوطة — حقل «منشآت العمل» يقبل أكثر من واحدة.') }}</li>@endforelse</ul>
    @if ($hcReps->isNotEmpty())<h4>من يغطيه</h4><ul class="wq-ppl">@foreach ($hcReps as $a)<li><b>{{ $hcRepNames[$a->emp_id] ?? '؟' }}</b>@if ($a->role)<small>{{ $a->role }}</small>@endif</li>@endforeach</ul>@endif
    {{-- قاعدةُ المنتج معلنةٌ في مكان قراءتها: هذا دليلُ معرفةٍ مهنيّ لا طرفُ بيع --}}
    <p class="wq-nil">سجلٌّ مهنيّ للتخطيط والزيارات فقط — لا يُربط بمبيعاتٍ ولا عمولاتٍ ولا أكواد إحالة.</p></div></section>
