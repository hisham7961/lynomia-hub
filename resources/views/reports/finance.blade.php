@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'التقارير المالية')
@section('content')
@component('partials.pagehead', ['icon' => '💰', 'title' => 'التقارير المالية', 'crumb' => 'الأدوات',
    'sub' => 'مبنية مباشرة على وحدة المالية — الملغاة والمسودات مستثناة'])
    <button class="btn ghost sm" data-print>🖨 طباعة</button>
@endcomponent
@if ($converted ?? false)
    @include('partials._convertedcur', ['currency' => $currency, 'what' => 'مجاميعُ هذا التقرير'])
@elseif ($mixed ?? false)
    @include('partials._mixedcur', ['currency' => $currency, 'what' => 'مستنداتك ومجاميعُ هذا التقرير',
                                    'missing' => $curMissing ?? []])
@endif
@php $mf = fn ($v, $c = null) => \App\Support\Finance\Currency::format($v, $c ?: $currency); @endphp
@if ($cards)
@php $net = $cards['inc'] - $cards['exp']; $netY = $cards['incY'] - $cards['expY']; $fMax = max(1, $cards['inc'], $cards['exp']); @endphp
<section class="pe-state">
    <div class="net {{ $net < 0 ? 'neg' : '' }}"><span>صافي الشهر</span><b>{{ $mf($net) }}</b><small>{{ $currency }}</small>
        <p>صافي السنة <b class="{{ $netY < 0 ? 'txt-bad' : '' }}">{{ $mf($netY) }}</b></p></div>
    <dl><div><dt>دخل هذا الشهر ({{ $currency }})</dt><dd>{{ $mf($cards['inc']) }}</dd><i class="in" style="--w:{{ round($cards['inc'] / $fMax * 100) }}%"></i></div>
        <div><dt>مصروف هذا الشهر</dt><dd>{{ $mf($cards['exp']) }}</dd><i class="out" style="--w:{{ round($cards['exp'] / $fMax * 100) }}%"></i></div>
        {{-- مساحةُ عميلٍ تضيّق القائمةَ ولا تضيّق هذا التقرير: لا رابطَ لا يطابق رقمَه --}}
        @php $opens = ! session('hub.client') && ! FieldMask::hidden('fin', \App\Support\Finance\MonthCards::READS); @endphp
        @foreach (\App\Support\Finance\MonthCards::PARTS as $part => [$name])<div><dt>{{ $name }}</dt><dd>@if ($opens && $cards[$part])<a href="{{ route('m.index', ['fin', 'month' => $part]) }}" title="المستندات خلف هذا الرقم">{{ $mf($cards[$part]) }}</a>@else{{ $mf($cards[$part]) }}@endif</dd></div>
        @endforeach</dl>
</section>
@if (($cards['billed'] && $cards['got']) || ($cards['owed'] && $cards['sent']))<p class="sub">الدخل والمصروف يجمعان الفواتير والدفعات. دفعة سُجّلت مستنداً مستقلاً عن فاتورة هنا تُحسب فيهما مرتين.</p>@endif
@else
<section class="pe-state"><div class="net"><span>صافي الشهر والسنة، ودخلُه ومصروفُه</span><b>•••</b><p>{{ FieldMask::TEXT }}</p></div></section>
@endif
<div class="card">
    <h3>📊 آخر ٦ أشهر — دخل مقابل مصروف</h3>
    @if ($seesTotals ?? true)
        @include('lds.chart', ['type' => 'bar', 'title' => 'دخل مقابل مصروف — آخر ٦ أشهر', 'labels' => collect($months)->pluck('l')->all(),
            'series' => [['name' => 'دخل', 'data' => collect($months)->pluck('i')->all()], ['name' => 'مصروف', 'data' => collect($months)->pluck('e')->all()]]])
    @else
        {{-- لا رسمَ: ارتفاعُ العمود رقمٌ مقروءٌ ولو حُجب نصُّه --}}
        @include('partials.empty', ['text' => 'المجاميع المالية محجوبة عن دورك — القوائم أدناه لما تراه أنت.', 'art' => 'locked'])
    @endif
</div>
<div class="kids pe-acct">
    <div class="card kid">
        <h3>⏳ مستحقات غير مدفوعة</h3>
        <table class="mini">
            @forelse ($unpaid ?? [] as $u)
                <tr>
                    <td><a href="{{ route('m.show', ['fin', $u->id]) }}">{{ FieldMask::title('fin', $u) ?: \Illuminate\Support\Str::limit($u->partner, 18) }}</a><div class="sub">{{ FieldMask::text('fin', 'partner', \Illuminate\Support\Str::limit($u->partner, 22)) }}</div></td>
                    <td class="mono acts">{{ FieldMask::hidden('fin', ['total', 'paid']) ? '••• محجوب' : $mf($u->total - $u->paid, $u->currency) . (filled($u->currency) && ! \App\Support\Finance\Currency::same($u->currency, $currency) ? ' ' . $u->currency : '') }}</td>
                    <td class="acts"><span class="bdg {{ hub_tone($u->state) }}">{{ $u->state }}</span></td>
                    <td class="mono sub acts">{{ FieldMask::text('fin', 'due', $u->due ? substr($u->due, 0, 10) : '—') }}</td>
                </tr>
            @empty
                <tr><td class="empty">{{ $unpaid === null ? FieldMask::TEXT : 'لا مستحقات معلقة 🎉' }}</td></tr>
            @endforelse
        </table>
    </div>
    <div class="card kid">
        <h3>🏆 أعلى مصادر الدخل</h3>
        <table class="mini">
            @forelse ($topPartners ?? [] as $p)
                <tr><td>{{ \Illuminate\Support\Str::limit($p->partner, 26) }}</td><td class="mono acts">{{ $mf($p->s) }}</td></tr>
            @empty
                <tr><td class="empty">{{ $topPartners === null ? FieldMask::TEXT : 'لا بيانات بعد' }}</td></tr>
            @endforelse
        </table>
        <h3 style="margin-top:14px">📋 حسب الحالة</h3>
        <table class="mini">
            @if ($byState === null)<tr><td class="empty">{{ FieldMask::TEXT }}</td></tr>@endif
            @foreach ($byState ?? [] as $st)
                <tr><td><span class="bdg {{ hub_tone($st->state) }}">{{ $st->state }}</span></td><td class="sub acts">{{ $st->c }}</td><td class="mono acts">{{ ($seesTotals ?? true) ? $mf($st->s) : '•••' }}</td></tr>
            @endforeach
        </table>
        <h3 style="margin-top:14px">🎯 مصروف السنة حسب مركز التكلفة</h3>
        <table class="mini">
            @forelse ($byCC ?? [] as $cc)
                <tr>
                    <td>{{ $cc->cc_id ? ($ccNames[$cc->cc_id] ?? '؟') : 'بلا مركز' }}</td>
                    <td class="sub acts">{{ $cc->c }}</td>
                    <td class="mono acts">{{ ($seesTotals ?? true) ? $mf($cc->s) : '•••' }}</td>
                </tr>
            @empty
                <tr><td class="empty">{{ $byCC === null ? FieldMask::TEXT : 'لا مصروفات هذه السنة' }}</td></tr>
            @endforelse
        </table>
    </div>
</div>
@endsection
