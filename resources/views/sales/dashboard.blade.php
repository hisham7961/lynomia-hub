@extends('layouts.app')
@section('title', 'لوحة المبيعات')
@section('content')
@php
    $c = $d['counts'];
    $money = fn ($map) => empty($map) ? '—' : collect($map)->map(fn ($v, $k) => number_format($v, 3) . ' ' . $k)->implode(' · ');
@endphp
@php
    $v = $d['valueByCur']; $pl = $d['pipeline'];
    $stages = [['مسودة ومراجعة', $c['draft'], $v['draft'], 'graphite'], ['مُرسلة وتفاوض', $c['sent'], $v['sent'], 'aqua'], ['مقبولة', $c['accepted'], $v['accepted'], 'teal']];
    $mx = max(1, $c['draft'], $c['sent'], $c['accepted']);
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('quotes')['color'] }}">
    <span class="lx-ico">💼</span><div><h2>لوحة المبيعات</h2><p>كل عملةٍ على حدة، بلا تحويل</p></div><div class="spacer"></div>
    @if (app(\App\Support\Platform\InformationArchitecture::class)->guard('company_sales', auth()->user()))<a class="btn ghost sm" href="{{ route('companysales.index') }}">مبيعات الشركة من أودو</a>@endif
    <a class="btn ghost sm" href="{{ route('m.index', 'quotes') }}">كل العروض</a>
</div>
<div class="wq-sale">
<section class="wq-funnel" aria-label="مراحل العروض">
    @foreach ($stages as [$n, $q, $val, $hue])
        <div class="{{ 'h-' . $hue }}" style="--w:{{ round(34 + 66 * $q / $mx) }}%"><p><b>{{ $q }}</b><span>{{ $n }}</span></p><small class="mono">{{ $money($val) }}</small></div>
    @endforeach
    <footer><span><b>{{ $c['lost'] }}</b> رُفضت أو انتهت</span><span class="{{ $c['expiring'] ? 'soon' : '' }}"><b>{{ $c['expiring'] }}</b> تنتهي خلال ٧ أيام</span></footer>
</section>
<aside class="wq-rates">
    <div class="wq-win"><svg viewBox="0 0 120 70" role="img" aria-label="معدّل الفوز {{ $d['winRate'] !== null ? $d['winRate'] . '٪' : 'لم يُقَس' }}"><path d="M10 62a50 50 0 0 1 100 0" pathLength="100"/>@if ($d['winRate'] !== null)<path class="on" d="M10 62a50 50 0 0 1 100 0" pathLength="100" stroke-dasharray="{{ min(100, $d['winRate']) }} 200"/>@endif</svg><b>{{ $d['winRate'] !== null ? $d['winRate'] . '٪' : '—' }}</b><span>معدّل الفوز</span></div>
    <dl>
        <div><dt>تحوّلت لمشاريع</dt><dd>{{ $d['convRate'] !== null ? $d['convRate'] . '٪' : '—' }}</dd></div>
        @if ($internal)<div><dt>متوسّط الهامش</dt><dd>{{ $d['avgMargin'] !== null ? $d['avgMargin'] . '٪' : '—' }}</dd></div>@endif
        <div><dt>متوسّط الخصم</dt><dd>{{ $d['avgDisc'] !== null ? $d['avgDisc'] . '٪' : '—' }}</dd></div>
        <div><dt>أيام حتى القبول</dt><dd>{{ $d['avgDays'] !== null ? $d['avgDays'] : '—' }}</dd></div>
        <div><dt>متكرّر شهرياً MRR</dt><dd class="mono">{{ $money($d['recurringByCur']['mrr']) }}</dd></div>
        <div><dt>متكرّر سنوياً ARR</dt><dd class="mono">{{ $money($d['recurringByCur']['arr']) }}</dd></div>
    </dl>
</aside>
</div>
<div class="wq-ledger">
    <div><h3>خطّ الأنابيب <small>{{ $pl['open'] ?? 0 }} فرصة مفتوحة</small></h3>
        <dl><div><dt>القيمة الخام</dt><dd class="mono">{{ number_format($pl['raw'] ?? 0, 3) }} {{ $pl['cur'] ?? '' }}</dd></div>
            {{-- «٠» تعني «لم يُقَس»: لا صفقةَ تحمل احتمالَ إغلاق — غيابُ مُدخَلٍ لا تنبّؤٌ بصفر --}}
            <div><dt>المرجَّح باحتمال الإغلاق</dt><dd>@if ($pl['weighted_measured'] ?? true)<span class="mono">{{ number_format($pl['weighted'] ?? 0, 3) }} {{ $pl['cur'] ?? '' }}</span>@else<span class="z" title="لا صفقةَ تحمل احتمالَ إغلاق — أضِف «الاحتمال» لتُحسب">— لم يُقَس</span>@endif</dd></div></dl></div>
    <div><h3>أعلى المسؤولين قبولاً</h3>
        @php $om = max(1, collect($d['byOwner'] ?? [])->max('count')); @endphp
        <ul class="wq-bars">@forelse ($d['byOwner'] ?? [] as $o)<li><span>{{ $o['name'] }}<small class="mono">{{ number_format($o['value'], 3) }} {{ $o['cur'] }}{{ $o['mixed'] ? ' (مختلطة)' : '' }}</small></span><i style="--w:{{ round($o['count'] / $om * 100) }}%"></i><b>{{ $o['count'] }}</b></li>@empty<li class="z">لا عروضٌ مقبولةٌ بعد</li>@endforelse</ul></div>
    <div><h3>أسباب الخسارة</h3>
        @php $lm = max(1, collect($d['lostReasons'] ?? [])->max('n')); @endphp
        <ul class="wq-bars bad">@forelse ($d['lostReasons'] ?? [] as $r)<li><span>{{ $r['reason'] }}</span><i style="--w:{{ round($r['n'] / $lm * 100) }}%"></i><b>{{ $r['n'] }}</b></li>@empty<li class="z">لا خسائرَ مسجَّلةٌ بسببها بعد</li>@endforelse</ul></div>
</div>
@endsection
