@extends('layouts.app')
@section('title', 'التكاليف والربحية')
@section('content')
@php $m = fn ($v) => number_format((float) $v, 2); @endphp
<div class="hero">
    <div>
        <h2>💰 التكاليف الفعلية وربحية المشاريع</h2>
        <div class="sub">الفواتير الصادرة مقابل ما كلّفه المشروع فعلاً. وما لا بيانَ له يُقال «لا بيان» لا يُعرض صفراً.</div>
    </div>
</div>

@if ($converted ?? false)
    @include('partials._convertedcur', ['currency' => $currency,
        'what' => 'الإيرادُ والربحُ والهامش أدناه'])
@elseif ($mixed ?? false)
    @include('partials._mixedcur', ['currency' => $currency,
        'what' => 'الإيرادُ والربحُ والهامش أدناه'])
@endif

@php $big = max(1, abs((float) $tot['revenue']), (float) $tot['cost']); @endphp
<section class="pe-pl">
    <div class="end {{ $tot['profit'] < 0 ? 'neg' : '' }}"><span>الربح الإجمالي</span><b>{{ $m($tot['profit']) }}</b><small>هامش الربح <b>{{ $tot['margin'] !== null ? $tot['margin'] . '٪' : '—' }}</b></small></div>
    <div class="bars"><p><span>الإيراد المفوتر ({{ $currency }})</span><b>{{ $m($tot['revenue']) }}</b></p><i class="rv" style="--w:{{ round(abs($tot['revenue']) / $big * 100) }}%"></i>
        <p><span>إجمالي التكلفة</span><b>{{ $m($tot['cost']) }}</b></p><i class="cs" style="--w:{{ round($tot['cost'] / $big * 100) }}%"></i>
        <small>{{ number_format($tot['hours'], 0) }} ساعة عمل مسجَّلة، وتكلفة التأخير التقديرية <b class="{{ $tot['delay'] > 0 ? 'txt-bad' : '' }}">{{ $m($tot['delay']) }}</b></small></div>
</section>

@php $pMax = max(1, collect($rows)->max(fn ($x) => max(abs((float) $x['pl']['revenue']['invoiced']), (float) $x['pl']['cost']['total']))); $kin = ['direct' => 'مسجَّلة', 'hours' => 'ساعات', 'servers' => 'سيرفرات', 'tools' => 'أدوات', 'external' => 'خارجية']; @endphp
<ul class="pe-legend" aria-label="مكوّنات التكلفة">@foreach ($kin as $kk => $kl)<li class="{{ 'c-' . $kk }}">{{ $kl }}</li>@endforeach</ul>
<div class="pe-proj">
        @forelse ($rows as $x)
            @php
                $pl = $x['pl'];
                // «لا بيان» بدل صفرٍ صامت — لكل مكوّنٍ على حدة (عيبُ الجولة 3 · V1)
                $has = collect($pl['cost']['components'] ?? [])->pluck('has', 'k');
                $cell = fn ($k) => ($has[$k] ?? true) ? $m($pl['cost'][$k]) : '—';
            @endphp
            <article class="{{ $pl['profit'] < 0 ? 'neg' : '' }}">
                <header><a href="{{ route('costs.index', ['p' => $x['p']->id]) }}"><b>{{ $x['p']->name }}</b></a><small>{{ $x['p']->status }}، {{ $pl['months'] }} شهر</small></header>
                <div class="pair">
                    <div class="b"><i class="rv" style="--w:{{ round(abs($pl['revenue']['invoiced']) / $pMax * 100, 1) }}%"></i><span>الإيراد <b>{{ $m($pl['revenue']['invoiced']) }}</b> محصّل {{ $m($pl['revenue']['collected']) }}@if ($pl['revenue']['uncollected'] > 0) <span class="bdg wn">متبقٍ {{ $m($pl['revenue']['uncollected']) }}</span>@endif</span></div>
                    <div class="b">@foreach ($kin as $kk => $kl)@if (($has[$kk] ?? true) && ($pl['cost'][$kk] ?? 0) > 0)<i class="{{ 'c-' . $kk }}" style="--w:{{ round($pl['cost'][$kk] / $pMax * 100, 1) }}%"></i>@endif @endforeach<span>التكلفة <b>{{ $m($pl['cost']['total']) }}</b>
                        @if (! ($pl['cost']['known'] ?? true))<span class="bdg bad" title="لا مكوّنَ واحدٌ مسجَّل — الصفرُ جهلٌ لا ربح">لا بيان</span>
                        @elseif ($pl['cost']['overlap'] ?? false)<span class="bdg wn" title="مسجَّلةٌ يدويّاً + مشتقّة — احتمالُ احتساب العمالة مرّتين">تقاطع</span>@endif</span></div>
                    <p>@foreach ($kin as $kk => $kl)<span title="{{ $kk === 'direct' ? 'حقلُ «التكلفة الفعلية» المسجَّل على المشروع' : $kl }}">{{ $kl }} <b>{{ $cell($kk) }}</b>@if ($kk === 'hours') ({{ $pl['hours']['logged'] }} س)@endif</span>@endforeach</p>
                </div>
                <div class="res"><b>{{ $m($pl['profit']) }}</b><span class="bdg {{ $pl['margin'] === null ? '' : ($pl['margin'] < 0 ? 'bad' : ($pl['margin'] < 20 ? 'wn' : 'ok')) }}">{{ $pl['margin'] !== null ? $pl['margin'] . '٪' : '—' }}</span>
                    @if ($pl['delay']['days'])<span class="bdg bad">تأخير {{ $pl['delay']['days'] }} يوم، {{ $m($pl['delay']['cost']) }}</span>@endif</div>
            </article>
        @empty
            <p class="pe-none">لا مشاريع بعد</p>
        @endforelse
</div>

<details class="pe-how"><summary>كيف تُحسب الأرقام؟</summary><p>
        <b>التكلفة المسجَّلة</b> = حقلُ «التكلفة الفعلية» على المشروع كما سجّلتَه بيدك — تُعدّ
        <b>تكلفةً مباشرةً مستقلّة</b> تُضاف إلى المشتقّات لا تحلّ محلَّها (لا صفَّ مرجعيَّ خلفها
        يُطابَق به ما تقاطع منه). فإن اجتمعت مع تكلفةٍ مشتقّة رُفع وسمُ <b>تقاطع</b>: إن كانت
        المسجَّلةُ تشمل العمالةَ فالعمالةُ محسوبةٌ مرّتين — يُعلَن ولا يُخفى.<br>
        <b>أجر الساعة</b> = (الراتب + البدلات) ÷ ({{ $rates['days'] }} يوم عمل × {{ $rates['hours'] }} ساعات) —
        يُضبطان من الإعدادات <span class="mono ltr">cost.work_days</span> و<span class="mono ltr">cost.work_hours</span>.
        متوسط الفريق حالياً <b>{{ $rates['avg'] }}</b> {{ $currency }}/ساعة، ويُستخدم لمن لا راتب مسجَّل له.<br>
        <b>تكلفة الساعات</b> = مجموع الساعات <b>الفعلية</b> في مهام المشروع × أجر ساعة منفّذها.<br>
        <b>السيرفرات والأدوات</b> = تكلفة الدورة مطبّعة شهرياً × أشهر تشغيل المشروع (وما كان «مرة واحدة» يُحتسب كاملاً).<br>
        <b>الخارجية</b> = أوامر الشراء + المستندات المالية من نوع «مصروف» المرتبطة بالمشروع.<br>
        <b>تكلفة التأخير</b> = أيام التأخر عن الإطلاق المتوقع × متوسط الحرق اليومي للمشروع.<br>
        ⚠️ الأرقام تعتمد على تسجيلك للساعات الفعلية وربط المصروفات بالمشروع — ما لا يُسجَّل لا يُحتسب.
    </p></details>
@endsection
