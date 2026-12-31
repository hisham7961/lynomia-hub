@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'خريطة الأثر')
@section('content')
<div class="tk-top"><h2>خريطة الأثر</h2><p>ماذا يسقط إن سقط هذا العنصر؟</p>
    <a class="btn ghost sm" href="{{ route('m.index', 'deps') }}">سجل الاعتماديات ←</a></div>

@include('partials.lens', ['lensModules' => ['deps']])

@if ($spof)
    <p class="im-spof">⚠️ <b>{{ $spof }}</b> <span>عنصراً يمثّل نقطة فشل مفردة — حرج أو يعتمد عليه أكثر من نظام.</span></p>
@endif

@forelse ($nodes as $n)
    @php $hue = $n['crit'] >= 4 ? 'coral' : ($n['crit'] >= 3 ? 'amber' : 'petrol'); @endphp
    <article class="im-fall {{ 'h-' . ($hue) }}">
        <div class="im-src">
            <b>{{ $n['name'] }}</b>
            <span>{{ FieldMask::text('deps', 'depType', implode('، ', $n['types'] ?: ['غير محدد'])) }}</span>
            <small>@if (FieldMask::hidden('deps', 'criticality'))الأهمية محجوبة عن دورك@elseif ($n['critLabel']){{ $n['critLabel'] }}@endif @if ($n['rto'] !== null)، تعافٍ مقبول {{ $n['rto'] }} ساعة@endif</small>
        </div>
        <div class="im-to">
            @if ($n['dependents'])
                <p>{{ $noDeps ? 'يسقط معه، وبعضه محجوب عن دورك' : 'يسقط معه ' . count($n['dependents']) . ' نظام' }}</p>
                <ol>@foreach ($n['dependents'] as $d)<li style="--i:{{ min($loop->index, 5) }}">{{ $d }}</li>@endforeach</ol>
            @elseif ($noDeps)
                <p class="tk-hint">ما يعتمد عليه محجوب عن دورك</p>
            @else
                <p class="tk-hint">لم يُحدَّد أي نظام يعتمد عليه — أكمل السجل ليصح الأثر</p>
            @endif
        </div>
        <dl>
            @if ($n['impacts'])<div><dt>الأثر</dt><dd>{{ \Illuminate\Support\Str::limit(implode(' · ', array_unique($n['impacts'])), 240) }}</dd></div>@endif
            @if (FieldMask::hidden('deps', 'fallback'))<div><dt>البديل</dt><dd>{{ FieldMask::TEXT }}</dd></div>@else
            <div class="{{ $n['fallback'] ? '' : 'none' }}"><dt>البديل</dt><dd>{{ $n['fallback'] ? \Illuminate\Support\Str::limit($n['fallback'], 160) : '⚠️ لا بديل مسجَّل — هذه أخطر من العطل نفسه' }}</dd></div>@endif
        </dl>
    </article>
@empty
    @include('partials.empty', ['icon' => '🕸️', 'text' => $blind ? 'اسم العنصر المعتمَد عليه محجوب عن دورك، فلا تُبنى الخريطة' : 'لا اعتماديات مسجَّلة بعد — سجّل ما يعتمد عليه كل نظام في وحدة «سجل الاعتماديات» لتُبنى الخريطة تلقائياً'])
@endforelse
@endsection
