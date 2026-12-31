@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'العهدة ودورة حياة الأصول')
@section('content')
@php
    // رقمٌ حُجب مصدرُه عن الدور يُكتب «محجوب»، وقسمُ الصيانة لمن لا يفتح وحدتَها لا يُذكر
    $n = fn ($v) => $v === null ? 'محجوب' : number_format($v, 0);
    $gone = \App\Support\Assets\AssetLife::hides();
    $mayLog = hub_can(auth()->user(), 'assetlog', 'v');
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('assets')['color'] }}">
    <span class="lx-ico">💼</span><div><h2>العهدة ودورة الحياة</h2><p>@if ($sum)<b>{{ number_format($sum['n']) }}</b> أصلاً، <b>{{ $n($sum['held']) }}</b> في عهدة أشخاص، <b>{{ $n($sum['inMaint']) }}</b> في الصيانة الآن@endif</p></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('assets.life', ['fresh' => 1]) }}">تحديث</a>
    @if (hub_can(auth()->user(), 'assetlog', 'a'))<a class="btn p sm" href="{{ route('m.create', 'assetlog') }}">＋ قيد صيانة</a>@endif
</div>
<div class="wq-life">
<section>
    {{-- قرار الإحلال: لا أحد يجمع فواتير الصيانة فيرى أنها تجاوزت الثمن --}}
    @if (count($replace))
    <h3>إصلاحه أغلى من إحلاله</h3>
    <ul class="wq-scale">@foreach ($replace as $r)
        <li class="{{ $r['pct'] >= 100 ? 'late' : 'soon' }}"><a href="{{ route('m.show', ['assets', $r['id']]) }}">{{ $r['name'] }}</a>
            <div class="wq-beam" aria-hidden="true"><i style="--w:{{ min(100, round($r['pct'] / 2)) }}%"></i></div>
            <p>صيانةٌ <b>{{ number_format($r['spent'], 0) }}</b> في {{ $r['times'] }} مرّة، وثمنه <b>{{ number_format($r['price'], 0) }}</b> <em>{{ $r['pct'] }}٪</em></p><small>{{ $r['verdict'] }}</small></li>
    @endforeach</ul>
    @endif
    <h3>ما يستحق التفاتاً <small>{{ count($flags) }}</small></h3>
    @if ($gone)<p class="wq-nil">لا يشمل المحجوبَ عن دورك: {{ implode('، ', $gone) }}.</p>@endif
    <ul class="wq-tags">@forelse ($flags as $f)
        <li class="{{ $f['tone'] === 'bad' ? 'late' : 'soon' }}"><b>{{ $f['kind'] }}</b><a href="{{ route('m.show', ['assets', $f['id']]) }}">{{ \Illuminate\Support\Str::limit($f['title'], 70) }}</a><small>{{ $f['why'] }}</small></li>
    @empty<li class="z">{{ $gone ? 'لا شيءَ في ما تراه.' : 'لا ضمانٌ ينتهي، ولا صيانةٌ فات موعدها، ولا أصلٌ خارج الخدمة معلَّق في الجرد.' }}</li>@endforelse</ul>
</section>
<aside>
    @if ($sum)<dl class="wq-purse"><div><dt>قيمة الشراء</dt><dd>{{ $n($sum['value']) }} @if ($sum['value'] !== null)<small>{{ $sum['cur'] }}</small>@endif</dd></div>@if ($mayLog)<div><dt>صيانة ١٢ شهراً</dt><dd>{{ $n($sum['spend12']) }}</dd></div>@endif</dl>@endif
    @if (FieldMask::hidden('assets', 'holderId'))<h3>من يحمل ماذا</h3><p class="wq-nil">{{ FieldMask::TEXT }}.</p>@endif
    @if (count($custody))
    <h3>من يحمل ماذا</h3>
    <ul class="wq-hold">@foreach ($custody as $c)
        <li class="{{ $c['gone'] ? 'late' : '' }}"><b>{{ $c['name'] }}</b>
            {{-- عهدةٌ باسم من لم يعد يعمل: تُستردّ أو تُنقل، ولا تبقى معلّقة --}}
            @if ($c['gone'])<em title="حسابٌ موقوف أو محذوف">لم يعد نشطاً</em>@endif
            <span>{{ $c['n'] }} قطعة{{ $c['value'] === null ? '' : '، ' . number_format($c['value'], 0) }}</span>
            <ul>@foreach ($c['items'] as $it)<li>{{ $it }}</li>@endforeach</ul></li>
    @endforeach</ul>
    <p class="wq-nil">استلام العهدة يُقرّه حائزها من صفحة الأصل، بوقتٍ وعنوانٍ وجهاز.</p>
    @endif
</aside>
</div>
@endsection
