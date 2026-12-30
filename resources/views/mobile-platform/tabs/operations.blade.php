{{-- التشغيل والصحّة (spec §37): فحوصٌ حقيقيّة — جوهريّةٌ تحسم الإجماليّ، وخارجيّةٌ
     تقول NOT_CONFIGURED صدقاً (لا تُحوَّل شرطُ إطلاقٍ إلى عُطلِ نظام). --}}
@php
    $tone = fn ($s) => \App\Support\Mobile\MobilePlatform::TONE[$s] ?? 'g';
    $lbl  = fn ($s) => \App\Support\Mobile\MobilePlatform::LABEL[$s] ?? $s;
    $tcT = fn ($t) => ['ok' => 't-ok', 'wn' => 't-wn', 'bad' => 't-bad'][$t] ?? 't-g';
@endphp

<section class="tc-vital {{ $tcT($tone($health['status'])) }}">
    <div><b>{{ $lbl($health['status']) }}</b><span>الحالةُ الإجماليّة (المكوّناتُ الجوهريّة)</span></div>
    <h3>مكوّناتٌ جوهريّة</h3>
    <ul>
        @foreach ($health['core'] as $c)
            <li class="{{ $tcT($tone($c['status'])) }}"><b>{{ $c['label'] }}</b><span class="tc-lamp">{{ $lbl($c['status']) }}</span><small>{{ $c['why'] }}</small></li>
        @endforeach
    </ul>
</section>

<section class="tc-plain">
    <h3>تبعيّاتٌ خارجيّة <small>شرطُ إطلاقٍ لا عُطل — لا تُهبِط الحالةَ الإجماليّة</small></h3>
    <ul class="tc-checks">
        @foreach ($health['external'] as $c)
            <li class="{{ $tcT($tone($c['status'])) }}"><b>{{ $c['label'] }}</b><span class="tc-lamp">{{ $lbl($c['status']) }}</span><small>{{ $c['why'] }}</small></li>
        @endforeach
    </ul>
</section>
