@extends('layouts.app')
@section('title', 'ربحية ' . $p->name)
@section('content')
@php
    $m = fn ($v) => number_format((float) $v, 2);
    $c = $pl['currency'];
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
        <div class="sub">مدة التشغيل {{ $pl['months'] }} شهر، ومتوسط الحرق {{ $m($pl['burn_day']) }} {{ $c }}/يوم</div>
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
    @if ($pl['byCurrency'] ?? [])
        <div class="pe-say"><div>تفصيلُ الإيراد بالعملة:
            {{ collect($pl['byCurrency'])->map(fn ($b) => $m($b['revenue']) . ' ' . $b['currency'] . ' (' . $b['docs'] . ' مستند)')->implode(' · ') }}</div></div>
    @endif
@endif
@php $inv = (float) $pl['revenue']['invoiced']; $top = max(0.01, $inv, (float) $pl['cost']['total']); $at = $inv; $pc = fn ($v) => round(max(0, $v) / $top * 100, 2); @endphp
{{-- شلّال: المفوترُ أولاً، ثم ينزل بكلِّ مكوّنِ تكلفة حتى الربح. والمكوّنُ الغائبُ يُقال
     «لا بيان» ولا يُعرض صفراً صامتاً: الصفرُ يُقرأ «لا تكلفة» وهو «لا تسجيل» (الجولة 3 · V1) --}}
<section class="pe-fall">
    <h3>توزيع التكلفة</h3>
    <ol>
        <li class="rv"><span>مفوتر ({{ $c }})<small>محصّل {{ $m($pl['revenue']['collected']) }}، متبقٍ {{ $m($pl['revenue']['uncollected']) }}</small></span><div><i style="--l:0%;--w:{{ $pc($inv) }}%"></i></div><b>{{ $m($inv) }}</b></li>
        @foreach ($buckets as $b)
            @php $v = (float) $b['v']; $lo = $at >= $v ? $at - $v : ($at > 0 ? 0 : -$at); if ($b['has']) $at -= $v; @endphp
            <li class="{{ $b['has'] ? 'c-' . $b['k'] : 'nil' }}"><span>{{ $icons[$b['k']] ?? '•' }} {{ $b['label'] }}</span>
                <div>@if ($b['has'])<i style="--l:{{ min(99, $pc($lo)) }}%;--w:{{ min(100 - min(99, $pc($lo)), $pc($v)) }}%"></i>@endif</div>
                @if ($b['has'])<b>− {{ $m($v) }} <small>{{ round($v / $max * 100) }}٪ من التكلفة</small></b>@else<b><span class="bdg wn">لا بيان</span></b>@endif</li>
        @endforeach
        <li class="end {{ $pl['profit'] < 0 ? 'neg' : '' }}"><span>الربح<small>إجمالي التكلفة {{ $m($pl['cost']['total']) }}</small></span><div><i style="--l:0%;--w:{{ min(100, $pc(abs($pl['profit']))) }}%"></i></div><b>{{ $m($pl['profit']) }} <small>هامش الربح {{ $pl['margin'] !== null ? $pl['margin'] . '٪' : '—' }}</small></b></li>
    </ol>
</section>

<div class="pe-two">
    <div class="pe-notes">
        @if ($pl['budget'])
            <p class="bud">{{ $pl['over'] > 0 ? 'تجاوز الميزانية' : 'متبقٍ من الميزانية' }} ({{ $m($pl['budget']) }}) <b class="{{ $pl['over'] > 0 ? 'txt-bad' : '' }}">{{ $m(abs($pl['over'])) }}</b></p>
        @endif
        @if (! ($pl['cost']['known'] ?? true))
            <div class="bdg bad" style="margin-top:8px">⚠️ لا بيانَ تكلفةٍ على هذا المشروع إطلاقاً — الصفرُ هنا جهلٌ لا ربح</div>
        @elseif (! empty($pl['cost']['missing']))
            <div class="sub" style="margin-top:8px">
                ⚠️ مكوّناتٌ بلا بيان: {{ implode(' · ', $pl['cost']['missing']) }} — التكلفةُ أدناها لا أقصاها.
            </div>
        @endif

        @if ($pl['cost']['overlap'] ?? false)
            {{-- عَلَمُ التقاطع (كعَلَمِ اختلاط العملات): يُعلَن ولا يُطرَح — لا صفَّ
                 مرجعيَّ خلف الحقلِ اليدويّ يُطابَق به ما تقاطع منه --}}
            <div class="bdg wn" style="margin-top:8px">
                ⚠️ التكلفةُ المسجَّلةُ يدويّاً تجتمع مع تكلفةٍ مشتقّة — إن كانت المسجَّلةُ تشمل العمالةَ فالعمالةُ محسوبةٌ مرّتين
            </div>
        @endif

        <div class="sub" style="margin-top:8px">
            {{ $pl['hours']['logged'] }} ساعة مسجَّلة من {{ $pl['hours']['people'] }} منفّذ،
            متوسط أجر الساعة {{ $pl['hours']['avg_rate'] }} {{ $c }}
        </div>
    </div>

    <div class="pe-notes delay">
        <h3>🐌 تكلفة التأخير</h3>
        @if ($pl['delay']['days'])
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
