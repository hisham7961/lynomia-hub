@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'مركز الإعلام والفعاليات')
@section('content')
@php
    $p = $m['pulse']; $may = $m['may'];
    $hm = fn ($k) => FieldMask::hidden('media', $k); $he = fn ($k) => FieldMask::hidden('events', $k);
    // كلُّ عملةٍ وحدَها حين لا سعرَ مسجَّلاً يجمعها
    $spent = $p['spend'] !== null || ! $p['spendBy'] ? number_format((float) $p['spend'], 0) . ' ' . $p['spendCur'] . ($p['converted'] ? ' (محوَّلاً بأسعار الصرف)' : '')
        : implode(' و', array_map(fn ($c, $v) => number_format($v, 0) . ' ' . $c, array_keys($p['spendBy']), $p['spendBy']));
    $eCur = fn ($e) => $he('currency') ? '' : ' ' . \App\Support\Finance\Currency::canon($e['currency']);
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('media')['color'] }}">
    <span class="lx-ico">📣</span><div><h2>مركز الإعلام والفعاليات</h2></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('media.center') }}?fresh=1">أعد الحساب</a>
</div>
<section class="wq-air">
    <div class="wq-reach">@if ($may['media'])<b>{{ $p['reach'] !== null ? number_format($p['reach']) : '—' }}</b><span>@if ($p['reach'] !== null)وصولٌ في ١٢ شهراً من {{ $p['items'] }} ظهوراً@elseif ($p['items'] !== null){{ $p['items'] }} ظهوراً في ١٢ شهراً، ووصولُها {{ FieldMask::TEXT }}@else الظهورُ والوصولُ بالأشهر: {{ FieldMask::TEXT }}@endif</span>@endif
        @if ($p['growth'] !== null)<em>نموّ الوصول {{ $p['growth'] >= 0 ? '▲ ' . $p['growth'] . '٪ في نصف السنة الأخير' : '▼ ' . abs($p['growth']) . '٪ تراجُع' }}</em>@endif
        <ul>@if ($may['media'] && $p['neg'] !== null)<li class="{{ $p['neg'] ? 'late' : '' }}"><b>{{ $p['neg'] }}</b> ظهورٌ سلبي</li>@endif
            @if ($may['events'])<li><b>{{ $p['events'] }}</b> فعاليات، {{ $he(['actualCost', 'currency']) ? 'وما أُنفق ' . FieldMask::TEXT : 'أُنفق ' . $spent }}</li>
            <li>@if ($p['leads'] !== null)<b>{{ number_format($p['leads']) }}</b> عملاء محتملون، {{ $he(['actualCost', 'currency']) ? 'وكلفتُهم ' . FieldMask::TEXT : ($p['perLead'] !== null ? 'كلفة العميل ' . number_format($p['perLead'], 2) . ' ' . $p['spendCur'] : 'بلا قياس') }}@else العملاءُ المحتملون {{ FieldMask::TEXT }}@endif</li>@endif</ul></div>
    @if (count($m['timeline']))
        <ol class="wq-wave" aria-label="{{ $hm('reach') ? 'عددُ الظهورات' : 'الوصول' }} شهراً بشهر">@foreach ($m['timeline'] as $t)<li class="{{ $t['neg'] ? 'neg' : '' }} {{ $t['n'] ? '' : 'nil' }}" title="{{ $t['label'] }} — {{ $t['reach'] !== null ? 'وصول ' . number_format($t['reach']) . ' · ' : '' }}{{ $t['n'] }} ظهوراً{{ $t['neg'] ? ' · فيه ظهورٌ سلبي' : '' }}"><i style="--v:{{ max(3, $t['pct']) }}%"></i><small>{{ $t['n'] ?: '' }}</small>@if ($loop->first || $loop->last)<span>{{ $t['label'] }}</span>@endif</li>@endforeach</ol>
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
        <div><small>{{ FieldMask::text('media', 'outlet', $c['outlet'] ?: '—') }}{{ $c['date'] ? '، ' . substr((string) $c['date'], 0, 10) : '' }}</small>
            <a href="{{ route('m.show', ['media', $c['id']]) }}">{{ \Illuminate\Support\Str::limit($c['title'], 52) }}</a>
            <p>@if ($c['reach'] !== null)<span>وصول {{ number_format($c['reach']) }}</span>@endif @if ($c['impact'])<span>{{ $c['impact'] }}</span>@endif @if ($c['type'])<span>{{ $c['type'] }}</span>@endif</p>
            @if ($c['speaker'] || $c['brand'])<small>{{ implode('، ', array_filter([$c['speaker'], $c['brand']])) }}</small>@endif
            @if ($c['url'])<a class="wq-go" href="{{ hub_safe_url($c['url']) }}" target="_blank" rel="noopener">افتح المادة</a>@endif</div>
    </li>
@empty<li class="z">لا ظهورات مسجَّلة بعد</li>@endforelse
</ul>
<header class="wq-h"><h3>الفعاليات والمعارض @if ($may['events'] && $he(['budget', 'actualCost']))<small>مبالغُها محجوبة عن دورك</small>@endif</h3><a class="btn ghost xs" href="{{ route('m.index', 'events') }}">كل الفعاليات</a></header>
<ul class="wq-tix">
@forelse (array_slice($m['events'], 0, 12) as $e)
    <li><div class="wq-stub">@if ($e['start'])<b>{{ \Illuminate\Support\Carbon::parse($e['start'])->format('d') }}</b><small class="mono">{{ \Illuminate\Support\Carbon::parse($e['start'])->format('Y-m') }}</small>@else<b>—</b><small>{{ FieldMask::text('events', 'dateStart', 'بلا موعد') }}</small>@endif</div>
        <div><a href="{{ route('m.show', ['events', $e['id']]) }}">{{ \Illuminate\Support\Str::limit($e['title'], 40) }}</a>@if ($e['status']) <span class="bdg">{{ $e['status'] }}</span>@endif
            <small>{{ $e['type'] ?: 'حدث' }}{{ $e['venue'] ? '، ' . $e['venue'] : '' }}@if ($e['owner'])، مسؤوله: {{ $e['owner'] }}@endif</small>
            @if ($e['spent'] !== null || $e['budget'] !== null)<p class="{{ $e['over'] ? 'late' : '' }}">@if ($e['spent'] !== null)أُنفق {{ number_format($e['spent'], 0) }}{{ $eCur($e) }}{{ $e['over'] ? ' (+' . $e['overPct'] . '٪)' : '' }}@endif @if ($e['budget'] !== null) من ميزانية {{ number_format($e['budget'], 0) }}{{ $eCur($e) }}@endif</p>@endif
            @if ($e['leads'] || $e['perLead'] !== null || $e['roi'] !== null)<p>@if ($e['leads']){{ $e['leads'] }} عميلاً محتملاً@endif @if ($e['perLead'] !== null) بكلفة {{ number_format($e['perLead'], 2) }}{{ $eCur($e) }}@endif @if ($e['roi'] !== null) عائد {{ number_format($e['roi'], 0) }}@endif</p>@endif
            @if ($e['results'])<p>{{ \Illuminate\Support\Str::limit($e['results'], 90) }}</p>@elseif ($e['ended'])<p class="soon">انتهى {{ $he('results') ? 'ونتائجُه ' . FieldMask::TEXT : 'بلا نتائج مسجَّلة' }}</p>@endif</div></li>
@empty<li class="z">لا فعاليات مسجَّلة بعد</li>@endforelse
</ul>
<div class="wq-ledger">
    @foreach (['منابرُنا' => [$m['outlets'], FieldMask::text('media', 'outlet', 'لا منابر مسجَّلة')], 'أصواتُنا' => [$m['voices'], FieldMask::text('media', 'speakerId', 'لم يُسجَّل متحدثٌ في أي ظهور')]] as $h => [$rows, $none])
        @php $mx = max(1, collect($rows)->max('n')); @endphp
        <div><h3>{{ $h }}</h3><ul class="wq-bars">@forelse ($rows as $o)<li><span>{{ $o['name'] }}<small>{{ implode('، ', array_filter([$o['reach'] !== null ? 'وصول ' . number_format($o['reach']) : '', ! empty($o['neg']) ? $o['neg'] . ' سلبي' : ''])) }}</small></span><i style="--w:{{ round($o['n'] / $mx * 100) }}%"></i><b>{{ $o['n'] }}</b></li>@empty<li class="z">{{ $none }}</li>@endforelse</ul></div>
    @endforeach
</div>
<p class="wq-nil">آخر حساب {{ \Illuminate\Support\Carbon::parse($m['at'])->diffForHumans() }}، من حقول «مركز الإعلام» و«الأحداث والمعارض». ارفع صورة كل ظهورٍ في «المرفق» لتظهر هنا.</p>
@endsection
