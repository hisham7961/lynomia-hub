@extends('layouts.app')
@section('title', 'سجلّ القدرات')
@section('content')
@php use App\Support\Platform\FeatureStatus; @endphp

<div class="hero">
    <div>
        <h2>🧩 سجلّ القدرات</h2>
        <div class="sub">ما تدعمه المنصّة وحالُه الآن. التوافرُ والصلاحيةُ فحصان مستقلّان.</div>
    </div>
    <a class="btn ghost sm" href="{{ route('settings.edit') }}">⚙️ الإعدادات</a>
</div>

@if (session('ok'))<div class="note ok">{{ session('ok') }}</div>@endif
@if (session('err'))<div class="note wn">{{ session('err') }}</div>@endif

{{-- الشريطُ قسمةُ القدرات على حالاتها — وكلُّ حالةٍ مرشِّح. الأرقامُ من `FeatureRegistry::counts` --}}
<nav class="au-st" aria-label="حالات القدرات">
    @foreach (FeatureStatus::ALL as $st)
        @php $n = $counts[$st] ?? 0; @endphp
        <a class="{{ FeatureStatus::tone($st) }}" style="flex-grow:{{ max(1, $n) }}" href="{{ route('features.index', ['status' => $status === $st ? null : $st]) }}" @if ($status === $st) aria-current="true" @endif><b>{{ $n }}</b><span>{{ FeatureStatus::icon($st) }} {{ FeatureStatus::labelAr($st) }}</span></a>
    @endforeach
</nav>

<form method="GET" action="{{ route('features.index') }}" class="us-bar au-ff" data-noguard>
    <input class="inp" id="fq" type="search" name="q" value="{{ $q }}" placeholder="اسم · مفتاح · مجال · حالة · مزوّد" aria-label="بحث في القدرات" autocomplete="off">
    <select class="inp" id="fdomain" name="domain" aria-label="المجال">
        <option value="">كل المجالات</option>
        @foreach ($domains as $dk => $d)<option value="{{ $dk }}" @selected($domain === $dk)>{{ $d['icon'] }} {{ $d['label_ar'] }}</option>@endforeach
    </select>
    <select class="inp" id="fstatus" name="status" aria-label="الحالة">
        <option value="">كل الحالات</option>
        @foreach ($statuses as $st)<option value="{{ $st }}" @selected($status === $st)>{{ FeatureStatus::labelAr($st) }}</option>@endforeach
    </select>
    <select class="inp" id="fflag" name="flag" aria-label="مرشّح">
        <option value="">بلا مرشّح</option>
        <option value="toggleable" @selected($flag === 'toggleable')>قابلٌ للتبديل</option>
        <option value="company" @selected($flag === 'company')>يُفعَّل لكلّ شركة</option>
        <option value="invariant" @selected($flag === 'invariant')>ثابتٌ نظاميّ</option>
        <option value="external" @selected($flag === 'external')>اعتمادٌ خارجيّ</option>
        <option value="mobile" @selected($flag === 'mobile')>خلفيّةُ جوالٍ جاهزة</option>
        <option value="configurable" @selected($flag === 'configurable')>يحتاج تهيئة</option>
    </select>
    <button class="btn sm" type="submit">تطبيق</button>
    @if ($q !== '' || $domain !== '' || $status !== '' || $flag !== '')
        <a class="btn ghost sm" href="{{ route('features.index') }}">مسح</a>
    @endif
    <span class="sub">عرض <b>{{ $shown }}</b> قدرة{{ $shown === 0 ? '' : 'اً' }}.</span>
</form>

<div class="au-doms">
@forelse ($groups as $dk => $g)
    <section>
        <h3>{{ $g['meta']['label_ar'] ?? $dk }} <small>{{ count($g['features']) }}</small></h3>
        <ul>
            @foreach ($g['features'] as $key => $f)
                <li class="{{ FeatureStatus::tone($f['status']) }}"><a href="{{ route('features.show', $key) }}" title="{{ $f['title_en'] }} · {{ $key }}">
                    <i aria-hidden="true"></i><b>{{ $f['title_ar'] }}</b>
                    <span>{{ FeatureStatus::labelAr($f['status']) }}@if ($f['toggleable_now'])، قابلٌ للتبديل@endif{{ $f['per_company'] ? '، يُفعَّل لكلّ شركة' : '' }}</span>
                    @if (! $f['available'] && ($f['reason'] ?? '') !== '')<small>{{ \Illuminate\Support\Str::limit($f['reason'], 70) }}</small>@endif
                    <bdi class="mono ltr">{{ $key }}</bdi></a></li>
            @endforeach
        </ul>
    </section>
@empty
    <p class="se-calm">لا قدرةَ تطابق المرشّح.</p>
@endforelse
</div>
@endsection
