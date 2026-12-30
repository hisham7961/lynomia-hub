@extends('layouts.app')
@section('title', 'مركز الإعلام والفعاليات')
@section('content')
@php $p = $m['pulse']; @endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('media')['color'] }}">
    <span class="lx-ico">📣</span><div><h2>مركز الإعلام والفعاليات</h2></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('media.center') }}?fresh=1">أعد الحساب</a>
</div>
<section class="wq-air">
    <div class="wq-reach"><b>{{ number_format($p['reach']) }}</b><span>وصولٌ في ١٢ شهراً من {{ $p['items'] }} ظهوراً</span>
        @if ($p['growth'] !== null)<em>نموّ الوصول {{ $p['growth'] >= 0 ? '▲ ' . $p['growth'] . '٪ في نصف السنة الأخير' : '▼ ' . abs($p['growth']) . '٪ تراجُع' }}</em>@endif
        <ul><li class="{{ $p['neg'] ? 'late' : '' }}"><b>{{ $p['neg'] }}</b> ظهورٌ سلبي</li><li><b>{{ $p['events'] }}</b> فعاليات، أُنفق {{ number_format($p['spend'], 0) }}</li><li><b>{{ number_format($p['leads']) }}</b> عملاء محتملون، {{ $p['perLead'] !== null ? 'كلفة العميل ' . number_format($p['perLead'], 2) : 'بلا قياس' }}</li></ul></div>
    @if (count($m['timeline']))
        <ol class="wq-wave" aria-label="الوصول شهراً بشهر">@foreach ($m['timeline'] as $t)<li class="{{ $t['neg'] ? 'neg' : '' }} {{ $t['n'] ? '' : 'nil' }}" title="{{ $t['label'] }} — وصول {{ number_format($t['reach']) }} · {{ $t['n'] }} ظهوراً{{ $t['neg'] ? ' · فيه ظهورٌ سلبي' : '' }}"><i style="--v:{{ max(3, $t['pct']) }}%"></i><small>{{ $t['n'] ?: '' }}</small>@if ($loop->first || $loop->last)<span>{{ $t['label'] }}</span>@endif</li>@endforeach</ol>
    @endif
</section>
@if (count($m['insights']))
<section class="wq-calls"><header class="wq-h"><h3>ما يستحق التفاتاً</h3></header>
    <ul>@foreach (array_slice($m['insights'], 0, 9) as $i)<li class="{{ $i['tone'] === 'bad' ? 'late' : 'soon' }}"><b>{{ $i['title'] }}</b><span>{{ $i['what'] }}</span><small>{{ $i['why'] }}</small></li>@endforeach</ul></section>
@endif
<header class="wq-h"><h3>كتالوج الظهورات</h3><a class="btn ghost xs" href="{{ route('m.index', 'media') }}">كل المواد</a></header>
<ul class="wq-wall">
@forelse (array_slice($m['catalogue'], 0, 24) as $c)
    <li class="{{ $c['photo'] ? 'pic' : '' }} {{ $c['negative'] ? 'late' : '' }}">
        @if ($c['photo'])<img src="{{ route('file.show', $c['photo']) }}" alt="" loading="lazy">@endif
        <div><small>{{ $c['outlet'] ?: '—' }}{{ $c['date'] ? '، ' . substr((string) $c['date'], 0, 10) : '' }}</small>
            <a href="{{ route('m.show', ['media', $c['id']]) }}">{{ \Illuminate\Support\Str::limit($c['title'], 52) }}</a>
            <p>@if ($c['reach'] !== null)<span>وصول {{ number_format($c['reach']) }}</span>@endif @if ($c['impact'])<span>{{ $c['impact'] }}</span>@endif @if ($c['type'])<span>{{ $c['type'] }}</span>@endif</p>
            @if ($c['speaker'] || $c['brand'])<small>{{ implode('، ', array_filter([$c['speaker'], $c['brand']])) }}</small>@endif
            @if ($c['url'])<a class="wq-go" href="{{ hub_safe_url($c['url']) }}" target="_blank" rel="noopener">افتح المادة</a>@endif</div>
    </li>
@empty<li class="z">لا ظهورات مسجَّلة بعد</li>@endforelse
</ul>
<header class="wq-h"><h3>الفعاليات والمعارض</h3><a class="btn ghost xs" href="{{ route('m.index', 'events') }}">كل الفعاليات</a></header>
<ul class="wq-tix">
@forelse (array_slice($m['events'], 0, 12) as $e)
    <li><div class="wq-stub">@if ($e['start'])<b>{{ \Illuminate\Support\Carbon::parse($e['start'])->format('d') }}</b><small class="mono">{{ \Illuminate\Support\Carbon::parse($e['start'])->format('Y-m') }}</small>@else<b>—</b><small>بلا موعد</small>@endif</div>
        <div><a href="{{ route('m.show', ['events', $e['id']]) }}">{{ \Illuminate\Support\Str::limit($e['title'], 40) }}</a>@if ($e['status']) <span class="bdg">{{ $e['status'] }}</span>@endif
            <small>{{ $e['type'] ?: 'حدث' }}{{ $e['venue'] ? '، ' . $e['venue'] : '' }}@if ($e['owner'])، مسؤوله: {{ $e['owner'] }}@endif</small>
            @if ($e['spent'] !== null || $e['budget'] !== null)<p class="{{ $e['over'] ? 'late' : '' }}">@if ($e['spent'] !== null)أُنفق {{ number_format($e['spent'], 0) }}{{ $e['over'] ? ' (+' . $e['overPct'] . '٪)' : '' }}@endif @if ($e['budget'] !== null) من ميزانية {{ number_format($e['budget'], 0) }}@endif</p>@endif
            @if ($e['leads'] || $e['perLead'] !== null || $e['roi'] !== null)<p>@if ($e['leads']){{ $e['leads'] }} عميلاً محتملاً@endif @if ($e['perLead'] !== null) بكلفة {{ number_format($e['perLead'], 2) }}@endif @if ($e['roi'] !== null) عائد {{ number_format($e['roi'], 0) }}@endif</p>@endif
            @if ($e['results'])<p>{{ \Illuminate\Support\Str::limit($e['results'], 90) }}</p>@elseif ($e['ended'])<p class="soon">انتهى بلا نتائج مسجَّلة</p>@endif</div></li>
@empty<li class="z">لا فعاليات مسجَّلة بعد</li>@endforelse
</ul>
<div class="wq-ledger">
    @foreach (['منابرُنا' => [$m['outlets'], 'لا منابر مسجَّلة'], 'أصواتُنا' => [$m['voices'], 'لم يُسجَّل متحدثٌ في أي ظهور']] as $h => [$rows, $none])
        @php $mx = max(1, collect($rows)->max('n')); @endphp
        <div><h3>{{ $h }}</h3><ul class="wq-bars">@forelse ($rows as $o)<li><span>{{ $o['name'] }}<small>وصول {{ number_format($o['reach']) }}@if (! empty($o['neg']))، {{ $o['neg'] }} سلبي@endif</small></span><i style="--w:{{ round($o['n'] / $mx * 100) }}%"></i><b>{{ $o['n'] }}</b></li>@empty<li class="z">{{ $none }}</li>@endforelse</ul></div>
    @endforeach
</div>
<p class="wq-nil">آخر حساب {{ \Illuminate\Support\Carbon::parse($m['at'])->diffForHumans() }}، من حقول «مركز الإعلام» و«الأحداث والمعارض». ارفع صورة كل ظهورٍ في «المرفق» لتظهر هنا.</p>
@endsection
