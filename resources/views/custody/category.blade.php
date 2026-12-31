@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'عهد الصنف — ' . $cat['name'])
@section('content')
@php
    $look = hub_mod_look('assets');
    $no = fn (string $k) => FieldMask::hidden('assets', $k);   // `$rows` بلا المحجوب
@endphp
<header class="rechead" style="--mh:{{ $look['color'] }}">
    <nav class="crumbs" aria-label="مسار التنقل">
        <a href="{{ route('custody.catalog') }}">كتالوج العهد</a>
        <span aria-hidden="true">‹</span>
        <b>{{ $cat['name'] }}</b>
    </nav>
    <div class="rh-row">
        <span class="mhico" aria-hidden="true">{{ $cat['icon'] }}</span>
        <div class="rh-id">
            <h2>{{ $cat['name'] }}</h2>
            <div class="rh-meta">
                <span class="bdg mono">الكود الأساسي: {{ $code }}</span>
                <span class="sub">{{ number_format($rows->total()) }} عهدة في هذا الصنف</span>
            </div>
        </div>
        <div class="spacer"></div>
        <div class="rh-acts">
            @if (hub_can(auth()->user(), 'assets', 'a'))
                <a class="btn p sm" href="{{ route('m.create', ['assets', 'type' => $cat['name']]) }}">＋ عهدة في هذا الصنف</a>
            @endif
        </div>
    </div>
</header>

<form method="GET" class="wq-find">
        <div class="fld">
            <label for="cq">بحث</label>
            <input class="inp" id="cq" type="search" name="q" value="{{ $q }}" placeholder="الكود · الاسم · السيريال · الموقع">
        </div>
        @unless ($no('status'))
        <div class="fld">
            <label for="cst">الحالة</label>
            <select class="inp" id="cst" name="status">
                <option value="">كل الحالات</option>
                @foreach ($statuses as $s)
                    <option value="{{ $s }}" @selected($status === $s)>{{ $s }}</option>
                @endforeach
            </select>
        </div>
        @endunless
        @unless ($no('holderId'))
        <div class="fld">
            <label for="chd">الحائز</label>
            <select class="inp" id="chd" name="holder">
                <option value="">الجميع</option>
                <option value="-" @selected($holder === '-')>بلا حائز (في المخزن)</option>
                @foreach ($holders as $hid => $hname)
                    <option value="{{ $hid }}" @selected($holder === (string) $hid)>{{ $hname }}</option>
                @endforeach
            </select>
        </div>
        @endunless
        <button class="btn p">صفِّ</button>
        <a class="btn ghost" href="{{ route('custody.category', $code) }}">امسح</a>
</form>
<ul class="wq-tagw">
@forelse ($rows as $a)
    <li>
        <a class="wq-tagb" href="{{ route('m.show', ['assets', $a->id]) }}">@if ($a->code)<bdi class="mono">{{ $a->code }}</bdi>@endif<b>{{ FieldMask::title('assets', $a) }}</b></a>
        <p>{{ $no('holderId') ? 'الحائز محجوب' : ($a->holder_id ? 'بيد ' . ($holders[$a->holder_id] ?? 'حسابٌ محذوف') : 'في المخزن') }}@if ($a->loc)، {{ $a->loc }}@endif</p>
        <p>@if ($a->status)<span class="bdg {{ hub_tone($a->status) }}">{{ $a->status }}</span>@endif @if ($a->serial)<bdi class="mono" title="السيريال">{{ $a->serial }}</bdi>@endif</p>
        <div class="wq-fa">@unless ($no('code'))<a href="{{ route('custody.label', $a->id) }}" target="_blank" rel="noopener">ملصق</a>@endunless<a href="{{ route('custody.spec', $a->id) }}" target="_blank" rel="noopener">مواصفات</a></div>
    </li>
@empty
    <li class="z">لا عهدة في هذا الصنف بهذه المعايير.</li>
@endforelse
</ul>
{{ $rows->links('partials.pagination') }}

@include('custody._insight')
@endsection
