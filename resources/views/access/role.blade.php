@extends('layouts.app')
@section('title', 'معاينة تنقّل الدور')
@section('content')
@component('partials.pagehead', ['icon' => '🔭', 'title' => 'معاينة الدور: ' . $role->name, 'crumb' => 'النظام',
    'sub' => 'ما يبلغه هذا الدور: حسابٌ لا انتحال'])
    <a class="btn ghost sm" href="{{ route('roles.edit', $role) }}">✏️ تحرير الدور</a>
    <a class="btn ghost sm" href="{{ route('access.index') }}">🔎 تشخيص مستخدم</a>
@endcomponent

<section class="ax-id lead">
    <i aria-hidden="true">🎭</i>
    <div><h3>{{ $role->name }}</h3>
        <dl><div><dt>وحدات مرئيّة</dt><dd class="ok">{{ count($nav['visible']) }}</dd></div><div><dt>مخفيّة</dt><dd>{{ count($nav['hidden']) }}</dd></div><div><dt>المستخدمون بهذا الدور</dt><dd>{{ $users->total() }}</dd></div></dl></div>
</section>
<p class="rk-hint">محسوبةٌ لمستخدمٍ داخليٍّ افتراضيٍّ بهذا الدور، بلا قيود شركة. القيودُ الفعلية لكل موظف تظهر في تشخيص المستخدم.</p>

<div class="ax-h"><h3>الصلاحيّة بالوحدات</h3><span class="ax-lg" aria-hidden="true"><span class="h-sky">عرض</span><span class="h-teal">إضافة</span><span class="h-amber">تعديل</span><span class="h-coral">حذف</span></span></div>
@include('access._matrix', ['why' => false])

<div class="ax-h"><h3>ما يظهر في قائمته</h3><small>{{ count($nav['visible']) }}</small></div>
<div class="ax-chips">@forelse ($nav['visible'] as $v)<span>{{ $v['label'] }}</span>@empty<span>لا وحداتٍ مرئيّة</span>@endforelse</div>

@include('access._fineperms', ['fine' => $fine, 'flags' => $flags])

@if ($users->count())
    <div class="ax-h"><h3>من يحمل هذا الدور</h3><small>{{ $users->total() }}</small></div>
    <ul class="ax-pp">
        @foreach ($users as $u)<li><a href="{{ route('access.index', ['user' => $u->id]) }}"><i aria-hidden="true">{{ mb_substr(preg_replace('/[^\p{L}]+/u', '', $u->name) ?: '؟', 0, 1) }}</i><b>{{ $u->name }}</b><small>{{ ['client' => 'عميل', 'adviser' => 'مستشار من الخارج'][$u->account_type] ?? 'داخليّ' }}، {{ $u->status }}، شخّص وصوله</small></a></li>@endforeach
    </ul>
    {{ $users->links('partials.pagination') }}
@endif
@endsection
