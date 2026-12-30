@extends('layouts.app')
@section('title', 'تكلفة الخدمات والتسعير')
@section('content')
@php
    $t = $d['totals'];
    $top = max(1, (float) collect($d['rows'])->max(fn ($r) => max((float) $r['priceM'], (float) $r['costM'])));
    $w = fn ($v) => round(max(0, (float) $v) / $top * 100, 1);
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('services')['color'] }}">
    <span class="lx-ico">🧮</span><div><h2>تكلفة الخدمات والتسعير</h2><p>سعرُ كل خدمةٍ شهرياً مقابل كلفتها، والأسوأ هامشاً أولاً</p></div>
    <div class="spacer"></div>
</div>
{{-- الإيراد الحقيقي من العقود السارية — لا من الأسعار المعلنة --}}
@if ($mrr['mixed'] ?? false)
    @include('partials._mixedcur', ['currency' => setting('app.currency', 'د.ك'),
        'what' => 'الإيرادُ المتكرر (MRR/ARR) وحصصُ الخدمات أدناه'])
@endif
<section class="wq-mrr">
    <div class="wq-big"><small>إيرادٌ شهري متكرر MRR</small><b>{{ number_format($mrr['mrr'], 1) }}</b><span>@unless ($mrr['mixed'] ?? false){{ $mrr['byCurrency'][0]['currency'] ?? setting('app.currency', 'د.ك') }}، @endunless{{ number_format($mrr['arr'], 1) }} سنوياً ARR، من {{ $mrr['contracts'] }} عقد عميل سارٍ</span></div>
    <div>
        @if ($mrr['mixed'] ?? false)<ul class="wq-cur">@foreach ($mrr['byCurrency'] ?? [] as $bc)<li><b>{{ $bc['currency'] }}</b><span class="mono">{{ number_format($bc['mrr'], 2) }} شهرياً</span><span class="mono">{{ number_format($bc['arr'], 2) }} سنوياً</span><small>{{ $bc['contracts'] }} عقود</small></li>@endforeach</ul>@endif
        @if ($mrr['byService'])
            @php $sm = max(0.01, (float) collect($mrr['byService'])->max('mrr')); @endphp
            <ul class="wq-bars">@foreach ($mrr['byService'] as $s)<li><span>@if ($s['id'])<a href="{{ route('m.show', ['services', $s['id']]) }}">{{ $s['name'] }}</a>@else{{ $s['name'] }}@endif<small>{{ $s['contracts'] }} عقود، {{-- نسبةٌ من مقامٍ مخلوطِ العملات لا معنى لها — تُكتم لا تُزوَّر --}}{{ ($mrr['mixed'] ?? false) ? 'الحصة —' : ($mrr['mrr'] > 0 ? round($s['mrr'] / $mrr['mrr'] * 100) : 0) . '٪ من الإيراد' }}</small></span><i style="--w:{{ ($mrr['mixed'] ?? false) ? 0 : round($s['mrr'] / $sm * 100) }}%"></i><b class="mono">{{ number_format($s['mrr'], 2) }}</b></li>@endforeach</ul>
        @endif
        @if ($mrr['unmapped'] || $mrr['oneTime'])<p class="wq-nil">@if ($mrr['unmapped'])<b class="txt-bad">{{ $mrr['unmapped'] }}</b> عقد بلا خدمة مربوطة. @endif
            {{-- العملةُ مُعلَنة، والاختلاطُ مُفصَّل: رقمٌ واحدٌ من عملتين بلا وسمٍ كذبة --}}
            @if ($mrr['oneTime'])<b>{{ number_format($mrr['oneTime'], 1) }}</b> عقود مرة واحدة خارج التكرار @if (! ($mrr['oneTimeMixed'] ?? false))— {{ $mrr['oneTimeByCurrency'][0]['currency'] ?? setting('app.currency', 'د.ك') }}@else<span class="bdg wn" title="لا محرّك تحويل في النظام — الرقمُ مجموعُ عملاتٍ مختلفة، اقرأه مؤشّراً">عملات مختلطة</span> {{ collect($mrr['oneTimeByCurrency'])->map(fn ($o) => number_format($o['total'], 0) . ' ' . $o['currency'])->implode(' · ') }}@endif @endif</p>@endif
    </div>
</section>
<ul class="wq-facts2">
    <li><b>{{ number_format($t['revenueM'], 1) }}</b>إيراد شهري مكافئ (المسعَّر فقط)</li><li><b>{{ number_format($t['costM'], 1) }}</b>كلفة شهرية مرصودة</li>
    <li class="{{ $t['underwater'] ? 'late' : '' }}"><b>{{ $t['underwater'] }}</b>خدمة تحت الماء</li><li class="{{ $t['unpriced'] ? 'soon' : '' }}"><b>{{ $t['unpriced'] }}</b>بلا سعر شهري</li><li><b>{{ $t['uncosted'] }}</b>بلا أي كلفة مرصودة</li>
</ul>
<ul class="wq-water">
@forelse ($d['rows'] as $r)
    <li class="{{ $r['margin'] !== null && $r['margin'] < 0 ? 'late' : ($r['marginPct'] !== null && $r['marginPct'] < 30 ? 'soon' : '') }}">
        <div class="wq-who"><a href="{{ route('m.show', ['services', $r['id']]) }}">{{ $r['name'] }}</a><small>{{ $r['kind'] ?: '—' }}، {{ $r['status'] ?: '—' }}@if ($r['price'] !== null)، {{ number_format($r['price'], 1) }} / {{ $r['cycle'] ?: 'شهري' }}@endif</small></div>
        <div class="wq-pair">
            <p><span class="{{ $r['priceM'] === null ? 'unk' : 'pr' }}" style="--w:{{ $r['priceM'] === null ? 30 : max(1, $w($r['priceM'])) }}%"></span><em>السعر {{ $r['priceM'] !== null ? number_format($r['priceM'], 1) : '—' }}</em></p>
            <p>@if ($r['costM'] === null)<span class="unk" style="--w:30%"></span>@else<span class="mix" style="--w:{{ max(1, $w($r['costM'])) }}%">@foreach (['declared' => 'a', 'serverM' => 'b', 'domainM' => 'c', 'toolsM' => 'd'] as $k => $cl)@if ($r[$k])<i class="{{ $cl }}" style="flex-grow:{{ (float) $r[$k] }}"></i>@endif @endforeach</span>@endif<em>الكلفة {{ $r['costM'] !== null ? number_format($r['costM'], 1) : '—' }}</em></p>
            <small>@if ($r['declared'] !== null)معلنة {{ number_format($r['declared'], 1) }} @endif @if ($r['serverM'] !== null) سيرفر {{ number_format($r['serverM'], 1) }}@if ($r['serverShared'] > 1) (حصتها من {{ $r['serverShared'] }})@endif @endif @if ($r['domainM'] !== null) دومين {{ number_format($r['domainM'], 1) }} @endif @if ($r['toolsM'] !== null) أدوات {{ number_format($r['toolsM'], 1) }} ({{ implode('، ', $r['toolNames']) }})@endif</small>
        </div>
        <strong>@if ($r['margin'] === null)<small>{{ $r['priceM'] === null ? 'بلا سعر' : 'بلا كلفة' }}</small>@else{{ number_format($r['margin'], 1) }}<small>{{ $r['marginPct'] !== null ? 'هامش ' . $r['marginPct'] . '٪' : 'هامش' }}</small>@endif</strong>
    </li>
@empty<li class="z">لا خدمات نشطة مسجَّلة</li>@endforelse
</ul>
<header class="wq-h"><h3>هوامش الباقات @if ($t['plansUnder'])<small class="txt-bad">{{ $t['plansUnder'] }} تبيع بأقل من كلفتها</small>@endif</h3></header>
<ul class="wq-packs">
@forelse ($d['plans'] as $p)
    <li class="{{ $p['margin'] !== null && $p['margin'] < 0 && ! $p['free'] ? 'late' : '' }}"><a href="{{ route('m.show', ['plans', $p['id']]) }}">{{ $p['name'] }}</a>@if ($p['free']) <span class="bdg">مجانية</span>@endif<small>{{ $p['service'] ?: '—' }}</small>
        <b>{{ $p['price'] !== null ? number_format($p['price'], 1) . ' ' . ($p['currency'] ?: '') . ' / ' . ($p['cycle'] ?: '—') : 'بلا سعر' }}</b>
        <small>الكلفة التقديرية {{ $p['unitCost'] !== null ? number_format($p['unitCost'], 1) : '—' }}، الهامش {{ $p['margin'] === null ? '—' : number_format($p['margin'], 1) . ($p['marginPct'] !== null ? ' (' . $p['marginPct'] . '٪)' : '') }}</small>
        <small class="{{ $p['priceAgeDays'] !== null && $p['priceAgeDays'] > 365 ? 'soon' : '' }}">@if ($p['priceAgeDays'] === null)لم تُسجَّل مراجعة سعر@elseif ($p['priceAgeDays'] > 365)روجع قبل {{ (int) floor($p['priceAgeDays'] / 30) }} شهراً، حان وقت المراجعة@else روجع قبل {{ $p['priceAgeDays'] }} يوم@endif</small></li>
@empty<li class="z">لا باقات مسجَّلة</li>@endforelse
</ul>
<details class="wq-panel"><summary>من أين تأتي هذه الأرقام؟</summary><div class="wq-pb"><p class="wq-nil">السعر شهرياً: سعر الخدمة مطبَّعاً (سنوي ÷ ١٢، ربع سنوي ÷ ٣)، و«مرة واحدة» لا شهرية لها.<br>السيرفر: كلفته ÷ عدد الخدمات المتشاركة فيه. الدومين: تسجيله السنوي ÷ ١٢. الأدوات: الاشتراكات التي يطابق اسمها اسم الخدمة. وهامش الباقة من «التكلفة التقديرية لتقديم الباقة».<br>«—» تعني أن المصدر لم يُسجَّل لا أن الكلفة صفر، وخدمةٌ بلا كلفة مرصودة هامشها غير معروف.</p></div></details>
@endsection
