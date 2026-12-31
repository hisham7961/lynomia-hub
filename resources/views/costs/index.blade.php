@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'التكاليف والربحية')
@section('content')
@php $m = fn ($v) => number_format((float) $v, 2); $hid = FieldMask::TEXT; $if = fn (string $k, $v) => $sees[$k] ? $m($v) : $hid; @endphp
<div class="hero">
    <div>
        <h2>💰 التكاليف الفعلية وربحية المشاريع</h2>
        <div class="sub">الفواتير الصادرة مقابل ما كلّفه المشروع فعلاً. وما لا بيانَ له يُقال «لا بيان» لا يُعرض صفراً.</div>
    </div>
</div>

@unless ($sees['profit'])<p class="pe-none">بعضُ أرقام هذه اللوحة {{ $hid }}، فلا يُحسب الربحُ والهامش لك.</p>@endunless
@if ($converted ?? false)
    @include('partials._convertedcur', ['currency' => $currency,
        'what' => 'الإيرادُ والربحُ والهامش أدناه'])
@elseif ($mixed ?? false)
    @include('partials._mixedcur', ['currency' => $currency,
        'what' => 'الإيرادُ والربحُ والهامش أدناه'])
@endif

@php $big = max(1, $sees['revenue'] ? abs((float) $tot['revenue']) : 0, $sees['cost'] ? (float) $tot['cost'] : 0); $bar = fn (string $k, $v) => $sees[$k] ? round(abs((float) $v) / $big * 100) : 0; @endphp
<section class="pe-pl">
    <div class="end {{ $sees['profit'] && $tot['profit'] < 0 ? 'neg' : '' }}"><span>الربح الإجمالي</span><b>{{ $if('profit', $tot['profit']) }}</b><small>هامش الربح <b>{{ ! $sees['profit'] ? $hid : ($tot['margin'] !== null ? $tot['margin'] . '٪' : '—') }}</b></small></div>
    <div class="bars"><p><span>الإيراد المفوتر ({{ $currency }})</span><b>{{ $if('revenue', $tot['revenue']) }}</b></p><i class="rv" style="--w:{{ $bar('revenue', $tot['revenue']) }}%"></i>
        <p><span>إجمالي التكلفة</span><b>{{ $if('cost', $tot['cost']) }}</b></p><i class="cs" style="--w:{{ $bar('cost', $tot['cost']) }}%"></i>
        <small>{{ $sees['logged'] ? number_format($tot['hours'], 0) . ' ساعة عمل مسجَّلة' : 'ساعات العمل ' . $hid }}، وتكلفة التأخير التقديرية <b class="{{ $sees['delay'] && $tot['delay'] > 0 ? 'txt-bad' : '' }}">{{ $if('delay', $tot['delay']) }}</b></small></div>
</section>

@php $pMax = max(1, collect($rows)->max(fn ($x) => max($sees['revenue'] ? abs((float) $x['pl']['revenue']['invoiced']) : 0, $sees['cost'] ? (float) $x['pl']['cost']['total'] : 0))); $kin = ['direct' => 'مسجَّلة', 'hours' => 'ساعات', 'servers' => 'سيرفرات', 'tools' => 'أدوات', 'external' => 'خارجية']; @endphp
<ul class="pe-legend" aria-label="مكوّنات التكلفة">@foreach ($kin as $kk => $kl)<li class="{{ 'c-' . $kk }}">{{ $kl }}</li>@endforeach</ul>
<div class="pe-proj">
        @forelse ($rows as $x)
            @php
                $pl = $x['pl'];
                // «لا بيان» بدل صفرٍ صامت — لكل مكوّنٍ على حدة (عيبُ الجولة 3 · V1)
                $has = collect($pl['cost']['components'] ?? [])->pluck('has', 'k');
                $cell = fn ($k) => ! $sees[$k] ? $hid : (($has[$k] ?? true) ? $m($pl['cost'][$k]) : '—');
            @endphp
            <article class="{{ $sees['profit'] && $pl['profit'] < 0 ? 'neg' : '' }}">
                <header><a href="{{ route('costs.index', ['p' => $x['p']->id]) }}"><b>{{ $x['p']->name }}</b></a><small>{{ FieldMask::text('projects', 'status', $x['p']->status) }}@unless (FieldMask::hidden('projects', ['startDate', 'launchAct']))، {{ $pl['months'] }} شهر@endunless</small></header>
                <div class="pair">
                    <div class="b"><i class="rv" style="--w:{{ $sees['revenue'] ? round(abs($pl['revenue']['invoiced']) / $pMax * 100, 1) : 0 }}%"></i><span>الإيراد <b>{{ $if('revenue', $pl['revenue']['invoiced']) }}</b> محصّل {{ $if('collected', $pl['revenue']['collected']) }}@if ($sees['collected'] && $pl['revenue']['uncollected'] > 0) <span class="bdg wn">متبقٍ {{ $m($pl['revenue']['uncollected']) }}</span>@endif</span></div>
                    <div class="b">@foreach ($kin as $kk => $kl)@if ($sees['cost'] && ($has[$kk] ?? true) && ($pl['cost'][$kk] ?? 0) > 0)<i class="{{ 'c-' . $kk }}" style="--w:{{ round($pl['cost'][$kk] / $pMax * 100, 1) }}%"></i>@endif @endforeach<span>التكلفة <b>{{ $if('cost', $pl['cost']['total']) }}</b>
                        @if (! $sees['cost'])
                        @elseif (! ($pl['cost']['known'] ?? true))<span class="bdg bad" title="لا مكوّنَ واحدٌ مسجَّل — الصفرُ جهلٌ لا ربح">لا بيان</span>
                        @elseif ($pl['cost']['overlap'] ?? false)<span class="bdg wn" title="مسجَّلةٌ يدويّاً + مشتقّة — احتمالُ احتساب العمالة مرّتين">تقاطع</span>@endif</span></div>
                    <p>@foreach ($kin as $kk => $kl)<span title="{{ $kk === 'direct' ? 'حقلُ «التكلفة الفعلية» المسجَّل على المشروع' : $kl }}">{{ $kl }} <b>{{ $cell($kk) }}</b>@if ($kk === 'hours' && $sees['logged']) ({{ $pl['hours']['logged'] }} س)@endif</span>@endforeach</p>
                </div>
                <div class="res"><b>{{ $if('profit', $pl['profit']) }}</b>@if ($sees['profit'])<span class="bdg {{ $pl['margin'] === null ? '' : ($pl['margin'] < 0 ? 'bad' : ($pl['margin'] < 20 ? 'wn' : 'ok')) }}">{{ $pl['margin'] !== null ? $pl['margin'] . '٪' : '—' }}</span>@endif
                    @if ($pl['delay']['days'] && $sees['late'])<span class="bdg bad">تأخير {{ $pl['delay']['days'] }} يوم@if ($sees['delay'])، {{ $m($pl['delay']['cost']) }}@endif</span>@endif</div>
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
        متوسط الفريق حالياً <b>{{ $sees['wage'] ? $rates['avg'] : $hid }}</b> @if ($sees['wage']){{ $currency }}/ساعة@endif، ويُستخدم لمن لا راتب مسجَّل له.<br>
        <b>تكلفة الساعات</b> = مجموع الساعات <b>الفعلية</b> في مهام المشروع × أجر ساعة منفّذها.<br>
        <b>السيرفرات والأدوات</b> = تكلفة الدورة مطبّعة شهرياً × أشهر تشغيل المشروع (وما كان «مرة واحدة» يُحتسب كاملاً).<br>
        <b>الخارجية</b> = أوامر الشراء + المستندات المالية من نوع «مصروف» المرتبطة بالمشروع.<br>
        <b>تكلفة التأخير</b> = أيام التأخر عن الإطلاق المتوقع × متوسط الحرق اليومي للمشروع.<br>
        ⚠️ الأرقام تعتمد على تسجيلك للساعات الفعلية وربط المصروفات بالمشروع — ما لا يُسجَّل لا يُحتسب.
    </p></details>
@endsection
