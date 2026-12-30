@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'جلسةُ جرد')
@section('content')
@php
    $isOpen = (string) $session->status === \App\Models\InventorySession::OPEN;
    $canEdit = hub_can(auth()->user(), 'assets', 'e');
    $tone = ['موجود' => 'ok', 'مفقود' => 'bad', 'انتقل' => 'mv', 'غير متوقع' => 'ex', 'معلّق' => 'un'];   // دلالةٌ بصريّةٌ لا أكثر
@endphp
@php $c = fn ($k) => (int) ($counts[$k] ?? 0); @endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('assets')['color'] }}">
    <span class="lx-ico">📋</span><div><h2>جلسةُ جرد <bdi class="mono lx-count">{{ \Illuminate\Support\Str::limit($session->id, 8, '') }}</bdi></h2>
        <p>{{ $session->status }}، فُتِحت {{ optional($session->created_at)->format('Y-m-d H:i') }}</p></div><div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('inventory.center') }}">كلُّ الجلسات</a>
</div>
@if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if (session('err'))<div class="flash bad">{{ session('err') }}</div>@endif
@if ($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif


<div class="wq-count2">
<section>
    @if ($canEdit && $isOpen)
        <form method="POST" action="{{ route('inventory.scan', $session->id) }}" class="wq-gun">@csrf
            <label for="ic">رمزُ الأصل</label>
            <input class="inp ltr" id="ic" name="code" placeholder="امسح أو اكتب" autofocus autocomplete="off" dir="ltr" required>
            <button class="btn p" type="submit">مسح</button></form>
    @endif
    {{-- العدُّ الكلّيُّ من تجميعِ القاعدة ($total) لا من صفحةِ العرض --}}
    <div class="wq-tally">
        <p class="wq-tt"><b>{{ $total }}</b> صنفاً مجمَّداً</p>
        <div class="wq-tbar" aria-hidden="true">@foreach ($tone as $k => $t)@if ($c($k))<i class="{{ $t }}" style="flex-grow:{{ $c($k) }}"></i>@endif @endforeach</div>
        <ul>@foreach ($tone as $k => $t)<li class="{{ $t }}"><b>{{ $c($k) }}</b> {{ $k }}</li>@endforeach</ul>
    </div>
    @if ($total === 0)<p class="wq-nil">لا أصنافَ في اللقطة.</p>
    @else
        <ul class="wq-bins">
        @foreach ($items as $it)
            <li class="{{ $tone[$it->verdict] ?? 'un' }}"><bdi class="mono">{{ data_get($it->snapshot, 'code') }}</bdi><b>{{ data_get($it->snapshot, 'name') }}</b><small>{{ data_get($it->snapshot, 'type') }}</small><em>{{ $it->verdict }}</em></li>
        @endforeach
        </ul>
        {{ $items->links('partials.pagination') }}
    @endif
</section>
<aside>
    <h3>شريطُ المسح <small>{{ $scansN }}</small></h3>
    <ol class="wq-tape">@forelse ($scans as $sc)
        {{-- رمزٌ من اللقطة المنطَّقة وحدَها — لا يُعرَض رمزٌ لأصلٍ خارجَ اللقطة/النطاق --}}
        <li><b>{{ $sc->result }}</b><bdi class="mono">{{ $sc->asset_id ? FieldMask::text('assets', 'code', $itemCodes[$sc->asset_id] ?? '—') : '—' }}</bdi><small>{{ $sc->by_id ? ($names[$sc->by_id] ?? '—') : '—' }} {{ optional($sc->at)->format('Y-m-d H:i') }}</small></li>
    @empty<li class="z">لا مسحاتٍ بعد.</li>@endforelse</ol>
    @if ($scansN > 200)<p class="wq-nil">المعروض الأحدث</p>@endif
    @if ($canEdit && $isOpen)
        <div class="wq-do"><form method="POST" action="{{ route('inventory.reconcile', $session->id) }}">@csrf<button class="btn ghost" type="submit">صالِح الآن</button></form>
        <form method="POST" action="{{ route('inventory.close', $session->id) }}" data-confirm-native="إغلاقُ الجلسة يمنع أيَّ مسحٍ بعده — متابعة؟">@csrf<button class="btn" type="submit">أغلق الجلسة</button></form></div>
    @endif
</aside>
</div>
@endsection
