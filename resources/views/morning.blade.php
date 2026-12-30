@extends('layouts.app')
@section('title', 'تشغيل اليوم')
@section('content')
<div class="hero">
    <div>
        <h2>☀️ مركز التشغيل اليومي</h2>
        <div class="sub">ما يحتاج قراراً أو تدخّلاً منك اليوم. آخر تحديث {{ $when->format('Y-m-d H:i') }}</div>
    </div>
</div>

@if (empty($cards))
    <div class="card"><div class="empty"><span class="big">🎉</span>
        @if ($masked) لا شيء يحتاج تدخلك الآن فيما يظهر لك @else لا شيء يحتاج تدخلك الآن — لا قرارات معلقة ولا تجاوزات ولا مستحقات قريبة @endif
    </div></div>
@else
    @php $urgent = collect($cards)->sum(fn ($c) => collect($c['rows'])->where('tone', 'bad')->count()); @endphp
    <p class="pe-count"><span><b>{{ collect($cards)->sum(fn ($c) => $c['n'] ?? $c['rows']->count()) }}</b> بنداً في {{ count($cards) }} أبواب</span>@if ($urgent)<span class="bad">{{ $urgent }} منها عاجلٌ في المعروض</span>@endif</p>
    <div class="pe-dawn">
        @foreach ($cards as $c)
            @php $hot = collect($c['rows'])->where('tone', 'bad')->count(); @endphp
            <section class="{{ $hot ? 'hot' : '' }}">
                <header><b>{{ $c['n'] ?? $c['rows']->count() }}</b><div><h3>{{ $c['ico'] }} {{ $c['title'] }}</h3><p>{{ $c['why'] }}</p></div></header>
                <ol>
                    @foreach ($c['rows'] as $r)
                        <li class="{{ $r['tone'] ?: '' }}"><div>@if ($r['u'])<a href="{{ $r['u'] }}">{{ \Illuminate\Support\Str::limit($r['t'], 60) }}</a>
                                @else {{ \Illuminate\Support\Str::limit($r['t'], 60) }} @endif
                                @if ($r['s'])<small>{{ $r['s'] }}</small>@endif</div>
                            @if ($r['tone'])<span class="bdg {{ $r['tone'] }}">{{ $r['tone'] === 'bad' ? 'عاجل' : 'انتبه' }}</span>@endif</li>
                    @endforeach
                </ol>
                @if ($c['link'])<a class="btn ghost xs" href="{{ $c['link'] }}">عرض الكل ←</a>@endif
            </section>
        @endforeach
    </div>
@endif
@if ($masked)<p class="sub">لا تظهر لك لأن أصلها محجوب عن دورك: {{ implode('، ', $masked) }}.</p>@endif
@endsection
