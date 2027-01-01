@extends('layouts.app')
@section('title', 'الكيانات القانونية')
@section('content')
@php use App\Models\LegalEntity; use App\Support\Law\{Countries, EntityScope}; @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏛️</span><div><h2>الكيانات القانونية</h2><p>من هو الشخصُ القانونيّ خلف كلِّ شركة، ومن يملكه، وما الذي يقترب موعدُه.</p></div><div class="spacer"></div>@if (\App\Support\Law\Rules\RuleScope::reads(auth()->user()))<a class="btn ghost" href="{{ route('law.rules.packs') }}">القواعد القانونية</a>@endif @if ($mayCreate && $entities->isNotEmpty())<a class="btn" href="{{ route('law.create') }}">ابدأ ملفَّ كيان</a>@endif</div>

@if ($entities->isNotEmpty())
<div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">الكيان</th><th scope="col">الدولة</th><th scope="col">الحال</th><th scope="col">شركاتُه</th></tr></thead><tbody>
    @foreach ($entities as $e)<tr><td><div class="lw-c"><a href="{{ route('law.entity', $e->id) }}"><bdi>{{ EntityScope::name(auth()->user(), $e) }}</bdi></a>@if ($e->form && ! in_array('form', $hidden, true))<small class="sub cb-l">{{ $e->form }}</small>@endif</div></td>
        <td><div class="lw-c">@if (in_array('country', $hidden, true))•••@else{{ Countries::name($e->country) }}@if ($e->place)<small class="sub cb-l">{{ $e->place }}</small>@endif @endif</div></td>
        <td>{{ $e->kind === 'planned' ? LegalEntity::KINDS['planned'] : LegalEntity::STATUSES[$e->status] }}</td>
        <td><div class="lw-c">@forelse ($e->links as $l)<span class="cb-l">{{ $companies[$l->company_id] ?? 'شركةٌ لا تظهر لحسابك' }}@if ($l->state === 'proposed') <span class="bdg wn">ينتظر التحقق</span>@endif</span>@empty<span class="sub">غيرُ مربوطٍ بشركة</span>@endforelse</div></td></tr>@endforeach</tbody></table></div>
@endif

@if ($without)
<section class="sl-src"><h3>شركاتٌ لم يُكتب كيانُها</h3><p class="wq-nil">يبدأ الملفُّ من بيانات الشركة المكتوبة، ثم يُربط بها.</p>
    <ul class="wq-acted">@foreach ($without as $id => $n)<li><span>{{ $n }}</span>@if ($mayCreate && EntityScope::onCompany(auth()->user(), $id, EntityScope::WRITE))<a href="{{ route('law.create', ['company' => $id]) }}">ابدأ ملفَّ كيانها</a>@endif</li>@endforeach</ul></section>
@elseif ($entities->isEmpty())
    @include('partials.empty', ['art' => 'empty', 'text' => $waiting ? 'كيانُ شركتك ينتظر من يتحقّق من ربطه، ثم يظهر هنا.' : 'لا كيانَ يصله حسابُك بعد.'])
@endif
@endsection
