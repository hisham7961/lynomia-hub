@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'العروض والفرص')
@section('content')
@php
    $c = $d['counts']; $see = $d['see']; $mask = FieldMask::TEXT;
    $money = fn ($map) => $map === null ? $mask : (empty($map) ? '—' : collect($map)->map(fn ($v, $k) => number_format($v, 3) . ' ' . $k)->implode(' · '));
    // نسبةٌ أو عدد: «محجوب عن دورك» غيرُ «لم يُقَس»
    $say = fn (bool $ok, $v, string $unit = '') => $ok ? ($v !== null ? $v . $unit : '—') : $mask;
@endphp
@php
    $v = $d['valueByCur']; $pl = $d['pipeline'];
    $steps = \App\Support\Reports\Charts\Funnel::of($d['reach']);
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('quotes')['color'] }}">
    <span class="lx-ico">💼</span><div><h2>العروض والفرص</h2><p>كل عملةٍ على حدة، بلا تحويل</p></div><div class="spacer"></div>
    @if (app(\App\Support\Platform\InformationArchitecture::class)->guard('company_sales', auth()->user()))<a class="btn ghost sm" href="{{ route('companysales.index') }}">مبيعات الشركة من أودو</a>@endif
    <a class="btn ghost sm" href="{{ route('m.index', 'quotes') }}">كل العروض</a>
</div>
@if (! $see['stage'])<p class="wq-say">حالاتُ العروض محجوبة عن دورك، فلا تُعرض هنا مراحلُها ولا نسبُها.</p>@else
<div class="wq-sale">
<div>
@if ($steps)@include('partials.charts.funnel', ['id' => 'ch-funnel', 'question' => 'كم عرضاً بلغ كلَّ خطوة؟', 'steps' => $steps])
@else<p class="wq-nil">لا عروضَ بعد.</p>@endif
<div class="ch-funnel"><footer><b>أين تقف الآن:</b>
    @foreach (['draft' => 'مسودةٌ ومراجعة', 'sent' => 'عند العميل', 'accepted' => 'مقبولة'] as $k => $n)<span><b>{{ $c[$k] }}</b> {{ $n }} <small class="mono">{{ $money($v[$k]) }}</small></span>@endforeach
    <span><b>{{ $c['lost'] }}</b> رُفضت أو انتهت</span>@if ($see['expiring'])<span class="{{ $c['expiring'] ? 'soon' : '' }}"><b>{{ $c['expiring'] }}</b> تنتهي خلال ٧ أيام</span>@endif</footer></div>
</div>
<aside class="wq-rates">
    <div class="wq-win"><svg viewBox="0 0 120 70" role="img" aria-label="معدّل الفوز {{ $d['winRate'] !== null ? $d['winRate'] . '٪' : 'لم يُقَس' }}"><path d="M10 62a50 50 0 0 1 100 0" pathLength="100"/>@if ($d['winRate'] !== null)<path class="on" d="M10 62a50 50 0 0 1 100 0" pathLength="100" stroke-dasharray="{{ min(100, $d['winRate']) }} 200"/>@endif</svg><b>{{ $d['winRate'] !== null ? $d['winRate'] . '٪' : '—' }}</b><span>معدّل الفوز</span></div>
    <dl>
        <div><dt>تحوّلت لمشاريع</dt><dd>{{ $d['convRate'] !== null ? $d['convRate'] . '٪' : '—' }}</dd></div>
        @if ($internal)<div><dt>متوسّط الهامش</dt><dd>{{ $say($see['margin'], $d['avgMargin'], '٪') }}</dd></div>@endif
        <div><dt>متوسّط الخصم</dt><dd>{{ $say($see['discount'], $d['avgDisc'], '٪') }}</dd></div>
        <div><dt>أيام حتى القبول</dt><dd>{{ $d['avgDays'] !== null ? $d['avgDays'] : '—' }}</dd></div>
        <div><dt>متكرّر شهرياً MRR</dt><dd class="mono">{{ $money($d['recurringByCur']['mrr']) }}</dd></div>
        <div><dt>متكرّر سنوياً ARR</dt><dd class="mono">{{ $money($d['recurringByCur']['arr']) }}</dd></div>
    </dl>
</aside>
</div>
@endif
<div class="wq-ledger">
    <div><h3>خطّ الأنابيب @if ($see['pipeline'])<small>{{ $pl['open'] ?? 0 }} فرصة مفتوحة</small>@endif</h3>
        @if (! $see['pipeline'])<p class="wq-nil">مراحلُ العملاء محجوبة عن دورك.</p>@else
        <dl><div><dt>القيمة الخام</dt><dd class="mono">{{ $see['value'] ? number_format($pl['raw'] ?? 0, 3) . ' ' . ($pl['cur'] ?? '') : $mask }}</dd></div>
            {{-- «٠» تعني «لم يُقَس»: لا صفقةَ تحمل احتمالَ إغلاق — غيابُ مُدخَلٍ لا تنبّؤٌ بصفر --}}
            <div><dt>المرجَّح باحتمال الإغلاق</dt><dd>@if (! $see['weighted']){{ $mask }}@elseif ($pl['weighted_measured'] ?? true)<span class="mono">{{ number_format($pl['weighted'] ?? 0, 3) }} {{ $pl['cur'] ?? '' }}</span>@else<span class="z" title="لا صفقةَ تحمل احتمالَ إغلاق — أضِف «الاحتمال» لتُحسب">— لم يُقَس</span>@endif</dd></div></dl>@endif</div>
    <div><h3>أعلى المسؤولين قبولاً</h3>
        @php $om = max(1, collect($d['byOwner'] ?? [])->max('count')); @endphp
        <ul class="wq-bars">@forelse ($d['byOwner'] ?? [] as $o)<li><span>{{ $o['name'] }}<small class="mono">{{ $o['value'] !== null ? number_format($o['value'], 3) . ' ' . $o['cur'] . ($o['mixed'] ? ' (مختلطة)' : '') : $mask }}</small></span><i style="--w:{{ round($o['count'] / $om * 100) }}%"></i><b>{{ $o['count'] }}</b></li>@empty<li class="z">{{ $see['owners'] ? 'لا عروضٌ مقبولةٌ بعد' : $mask }}</li>@endforelse</ul></div>
    <div><h3>أسباب الخسارة</h3>
        @php $lm = max(1, collect($d['lostReasons'] ?? [])->max('n')); @endphp
        <ul class="wq-bars bad">@forelse ($d['lostReasons'] ?? [] as $r)<li><span>{{ $r['reason'] }}</span><i style="--w:{{ round($r['n'] / $lm * 100) }}%"></i><b>{{ $r['n'] }}</b></li>@empty<li class="z">{{ $see['reasons'] ? 'لا خسائرَ مسجَّلةٌ بسببها بعد' : $mask }}</li>@endforelse</ul></div>
</div>
@endsection
