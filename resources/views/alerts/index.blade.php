@extends('layouts.app')
@section('title', 'ينتهي قريباً')
@section('content')
@component('partials.pagehead', ['icon' => '⏳', 'title' => 'ينتهي قريباً', 'crumb' => 'الأدوات',
    'sub' => 'حقولُ الانتهاء والتجديد والاستحقاق ووثائقُ السجلات: ' . hub_radar_window() . ' يوماً إلى الأمام و' . hub_radar_lookback() . ' يوماً للمنتهي، ويتحدث كل 10 دقائق'])
    <a class="btn ghost sm" href="{{ route('alerts', ['fresh' => 1]) }}">↻ تحديث الآن</a>
@endcomponent
{{-- خطُّ عدٍّ تنازليّ: ما فات ← هذا الأسبوع ← لاحقاً، والرقمُ أيامُه --}}
<div class="au-cd">
@foreach ([['🔴 متأخر — انتهى فعلاً', $late, 'bad'], ['🟠 خلال ٧ أيام', $week, 'wn'], ['🟡 لاحقاً', $month, 'g']] as [$title, $set, $tone])
    @if ($set->count())
        <section class="{{ $tone }}">
            <h3>{{ $title }} <span class="bdg {{ $tone }}">{{ $set->count() }}</span></h3>
            <ul>
                @foreach ($set as $i)
                    <li><a href="{{ hub_expiry_url($i) }}">
                        <span class="au-dn">@if ($i['days'] === 0)<b>اليوم</b>@else<b>{{ abs($i['days']) }}</b><small>{{ $i['days'] < 0 ? 'يوم تأخير' : 'يوم باقٍ' }}</small>@endif</span>
                        <span><b>{{ \Illuminate\Support\Str::limit($i['name'], 40) }}</b><small>{{ $i['flabel'] }} · {{ $i['mlabel'] }}</small><bdi class="mono ltr">{{ $i['date'] }}</bdi></span></a></li>
                @endforeach
            </ul>
        </section>
    @endif
@endforeach
</div>
@if (! $late->count() && ! $week->count() && ! $month->count())
    {{-- صارت النافذةُ رقماً واحداً (N-6 · `hub_radar_window`) تقرؤه الحقولُ
         والوثائقُ ومسحُ صاحبِ الشأنِ معاً — فالجملةُ تُصرّح به بدل أن تقول
         «قريباً» مبهمةً خشيةَ أن تكذبَ نصفَ الصفحة. --}}
    <div class="se-calm">
        لا شيء ينتهي خلال {{ hub_radar_window() }} يوماً فيما تراه صلاحيّتُك
    </div>
@endif
@if ($withheld)
    <p class="sub">🔒 مواعيد لا تظهر لك هنا لأن تاريخها أو حالتها محجوبة عن دورك: {{ implode(' · ', $withheld) }}</p>
@endif
@endsection
