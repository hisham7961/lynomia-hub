@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'ربحية ' . $p->name)
@section('content')
@php
    $m = fn ($v) => number_format((float) $v, 2);
    $c = $pl['currency']; $hid = FieldMask::TEXT;
    $if = fn (string $k, $v) => $sees[$k] ? $m($v) : $hid;
    // تركيبُ الرقم كما يعيده `hub_project_pl` — لا قائمةَ دلاءٍ ثانيةٌ في الشاشة
    // (عيبُ الجولة 3 · V1: «التكلفة المسجَّلة يدويّاً» كانت غائبةً عن الحساب أصلاً)
    $icons = ['direct' => '✍️', 'hours' => '👥', 'servers' => '🖥️',
              'tools' => '🧰', 'external' => '🌐'];
    $buckets = $pl['cost']['components'] ?? [];
    $max = max(0.01, $pl['cost']['total']);
@endphp
<div class="hero">
    <div>
        <h2>💰 ربحية: {{ $p->name }}</h2>
        <div class="sub">@if (FieldMask::hidden('projects', ['startDate', 'launchAct']))مدة التشغيل {{ $hid }}@else مدة التشغيل {{ $pl['months'] }} شهر@endif، ومتوسط الحرق {{ $sees['burn'] ? $m($pl['burn_day']) . ' ' . $c . '/يوم' : $hid }}</div>
    </div>
    <div style="display:flex;gap:6px">
        <a class="btn ghost sm" href="{{ route('costs.index', ['p' => $p->id, 'fresh' => 1]) }}">↻ إعادة الحساب</a>
        <a class="btn ghost sm" href="{{ route('m.show', ['projects', $p->id]) }}">صفحة المشروع ←</a>
        <a class="btn ghost sm" href="{{ route('costs.index') }}">كل المشاريع ←</a>
    </div>
</div>

{{-- `hub_project_pl` يحسب `mixed` و`byCurrency` — وكانت الشاشةُ تقرأ `currency`
     وحدها فتعرض إيراداً وتكلفةً وربحاً بلصيقةٍ واحدة فوق صفوفٍ بعملتين --}}
@if ($pl['converted'] ?? false)
    @include('partials._convertedcur', ['currency' => $c, 'what' => 'أرقامُ الإيراد والتكلفة والربح هنا'])
@elseif ($pl['mixed'] ?? false)
    @include('partials._mixedcur', ['currency' => $c, 'what' => 'أرقامُ الإيراد والتكلفة والربح هنا'])
    @if (($pl['byCurrency'] ?? []) && $sees['revenue'])
        <div class="pe-say"><div>تفصيلُ الإيراد بالعملة:
            {{ collect($pl['byCurrency'])->map(fn ($b) => $m($b['revenue']) . ' ' . $b['currency'] . ' (' . $b['docs'] . ' مستند)')->implode(' · ') }}</div></div>
    @endif
@endif
{{-- والشلّالُ بأطواله لمن يرى طرفَي الربح: طولُ شريطٍ واحدٍ نسبةٌ من الآخر، فيُستخرَج المحجوبُ منه --}}
@php $inv = (float) $pl['revenue']['invoiced']; $top = max(0.01, $inv, (float) $pl['cost']['total']); $at = $inv; $pc = fn ($v) => $sees['profit'] ? round(max(0, $v) / $top * 100, 2) : 0; @endphp
{{-- شلّال: المفوترُ أولاً، ثم ينزل بكلِّ مكوّنِ تكلفة حتى الربح. والمكوّنُ الغائبُ يُقال
     «لا بيان» ولا يُعرض صفراً صامتاً: الصفرُ يُقرأ «لا تكلفة» وهو «لا تسجيل» (الجولة 3 · V1) --}}
<section class="pe-fall">
    <h3>توزيع التكلفة</h3>
    <ol>
        <li class="rv"><span>مفوتر ({{ $c }})<small>محصّل {{ $if('collected', $pl['revenue']['collected']) }}، متبقٍ {{ $if('collected', $pl['revenue']['uncollected']) }}</small></span><div><i style="--l:0%;--w:{{ $pc($inv) }}%"></i></div><b>{{ $if('revenue', $inv) }}</b></li>
        @foreach ($buckets as $b)
            @php $v = (float) $b['v']; $lo = $at >= $v ? $at - $v : ($at > 0 ? 0 : -$at); if ($b['has']) $at -= $v; @endphp
            <li class="{{ $b['has'] && $sees[$b['k']] ? 'c-' . $b['k'] : 'nil' }}"><span>{{ $icons[$b['k']] ?? '•' }} {{ $b['label'] }}</span>
                <div>@if ($b['has'] && $sees['profit'])<i style="--l:{{ min(99, $pc($lo)) }}%;--w:{{ min(100 - min(99, $pc($lo)), $pc($v)) }}%"></i>@endif</div>
                @if (! $sees[$b['k']])<b>{{ $hid }}</b>@elseif ($b['has'])<b>− {{ $m($v) }} @if ($sees['cost'])<small>{{ round($v / $max * 100) }}٪ من التكلفة</small>@endif</b>@else<b><span class="bdg wn">لا بيان</span></b>@endif</li>
        @endforeach
        <li class="end {{ $sees['profit'] && $pl['profit'] < 0 ? 'neg' : '' }}"><span>الربح<small>إجمالي التكلفة {{ $if('cost', $pl['cost']['total']) }}</small></span><div><i style="--l:0%;--w:{{ min(100, $pc(abs($pl['profit']))) }}%"></i></div><b>{{ $if('profit', $pl['profit']) }} @if ($sees['profit'])<small>هامش الربح {{ $pl['margin'] !== null ? $pl['margin'] . '٪' : '—' }}</small>@endif</b></li>
    </ol>
</section>

<div class="pe-two">
    <div class="pe-notes">
        @if ($pl['budget'] && $sees['budget'] && $sees['cost'])
            <p class="bud">{{ $pl['over'] > 0 ? 'تجاوز الميزانية' : 'متبقٍ من الميزانية' }} ({{ $m($pl['budget']) }}) <b class="{{ $pl['over'] > 0 ? 'txt-bad' : '' }}">{{ $m(abs($pl['over'])) }}</b></p>
        @endif
        @if (! $sees['cost'])
            <div class="sub" style="margin-top:8px">بعضُ مكوّنات التكلفة {{ $hid }}، فلا مجموعَ لها ولا ربح.</div>
        @elseif (! ($pl['cost']['known'] ?? true))
            <div class="bdg bad" style="margin-top:8px">⚠️ لا بيانَ تكلفةٍ على هذا المشروع إطلاقاً — الصفرُ هنا جهلٌ لا ربح</div>
        @elseif (! empty($pl['cost']['missing']))
            <div class="sub" style="margin-top:8px">
                ⚠️ مكوّناتٌ بلا بيان: {{ implode(' · ', $pl['cost']['missing']) }} — التكلفةُ أدناها لا أقصاها.
            </div>
        @endif

        @if ($sees['cost'] && ($pl['cost']['overlap'] ?? false))
            {{-- عَلَمُ التقاطع (كعَلَمِ اختلاط العملات): يُعلَن ولا يُطرَح — لا صفَّ
                 مرجعيَّ خلف الحقلِ اليدويّ يُطابَق به ما تقاطع منه --}}
            <div class="bdg wn" style="margin-top:8px">
                ⚠️ التكلفةُ المسجَّلةُ يدويّاً تجتمع مع تكلفةٍ مشتقّة — إن كانت المسجَّلةُ تشمل العمالةَ فالعمالةُ محسوبةٌ مرّتين
            </div>
        @endif

        <div class="sub" style="margin-top:8px">
            @if ($sees['logged']){{ $pl['hours']['logged'] }} ساعة مسجَّلة@if ($sees['hours']) من {{ $pl['hours']['people'] }} منفّذ@endif @else ساعات العمل {{ $hid }}@endif،
            متوسط أجر الساعة {{ $sees['wage'] ? $pl['hours']['avg_rate'] . ' ' . $c : $hid }}
        </div>
    </div>

    <div class="pe-notes delay">
        <h3>🐌 تكلفة التأخير</h3>
        @if (! $sees['late'])
            <p class="pe-none">موعد الإطلاق {{ $hid }}</p>
        @elseif ($pl['delay']['days'] && ! $sees['delay'])
            <div class="sub" style="margin-top:6px">تأخّر الإطلاق <b>{{ $pl['delay']['days'] }} يوماً</b> عن الموعد المتوقع، وكلفة التأخير {{ $hid }}.</div>
        @elseif ($pl['delay']['days'])
            <div><b class="txt-bad">{{ $m($pl['delay']['cost']) }}</b> <span class="sub">{{ $c }}</span></div>
            <div class="sub" style="margin-top:6px">
                تأخّر الإطلاق <b>{{ $pl['delay']['days'] }} يوماً</b> عن الموعد المتوقع، وكل يوم يكلّف
                {{ $m($pl['burn_day']) }} {{ $c }} من الحرق الجاري — هذا ما دفعتَه ثمناً للتأخير وحده.
            </div>
        @else
            @include('partials.empty', ['icon' => '🎉', 'text' => 'لا تأخير عن الموعد المتوقع'])
        @endif
    </div>
</div>
@endsection
