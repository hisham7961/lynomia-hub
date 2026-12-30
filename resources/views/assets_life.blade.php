@extends('layouts.app')
@section('title', 'العهدة ودورة حياة الأصول')
@section('content')
<div class="lx-head" style="--mh:{{ hub_mod_look('assets')['color'] }}">
    <span class="lx-ico">💼</span><div><h2>العهدة ودورة الحياة</h2><p>@if ($sum)<b>{{ number_format($sum['n']) }}</b> أصلاً، <b>{{ number_format($sum['held']) }}</b> في عهدة أشخاص، <b>{{ number_format($sum['inMaint']) }}</b> في الصيانة الآن@endif</p></div>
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
    <ul class="wq-tags">@forelse ($flags as $f)
        <li class="{{ $f['tone'] === 'bad' ? 'late' : 'soon' }}"><b>{{ $f['kind'] }}</b><a href="{{ route('m.show', ['assets', $f['id']]) }}">{{ \Illuminate\Support\Str::limit($f['title'], 70) }}</a><small>{{ $f['why'] }}</small></li>
    @empty<li class="z">لا ضمانٌ ينتهي، ولا صيانةٌ فات موعدها، ولا أصلٌ خارج الخدمة معلَّق في الجرد.</li>@endforelse</ul>
</section>
<aside>
    @if ($sum)<dl class="wq-purse"><div><dt>قيمة الشراء</dt><dd>{{ number_format($sum['value'], 0) }} <small>{{ $sum['cur'] }}</small></dd></div><div><dt>صيانة ١٢ شهراً</dt><dd>{{ number_format($sum['spend12'], 0) }}</dd></div></dl>@endif
    @if (count($custody))
    <h3>من يحمل ماذا</h3>
    <ul class="wq-hold">@foreach ($custody as $c)
        <li class="{{ $c['gone'] ? 'late' : '' }}"><b>{{ $c['name'] }}</b>
            {{-- عهدةٌ باسم من لم يعد يعمل: تُستردّ أو تُنقل، ولا تبقى معلّقة --}}
            @if ($c['gone'])<em title="حسابٌ موقوف أو محذوف">لم يعد نشطاً</em>@endif
            <span>{{ $c['n'] }} قطعة، {{ number_format($c['value'], 0) }}</span>
            <ul>@foreach ($c['items'] as $it)<li>{{ $it }}</li>@endforeach</ul></li>
    @endforeach</ul>
    <p class="wq-nil">استلام العهدة يُقرّه حائزها من صفحة الأصل، بوقتٍ وعنوانٍ وجهاز.</p>
    @endif
</aside>
</div>
@endsection
