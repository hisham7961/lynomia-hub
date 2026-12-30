@extends('layouts.app')
@section('title', 'عهدتي')
@section('content')

<div class="hero">
    <div>
        <h2>🧰 عهدتي</h2>
        <div class="sub">كلُّ ما هو مسجَّلٌ بحوزتك الآن، وتاريخُ حركات عهدتك — تسلُّماً واسترداداً.</div>
    </div>
    <a class="btn ghost sm" href="{{ route('portal.me') }}">← بوابتي</a>
</div>

<section class="pe-tags">
    <h3>بحوزتي الآن <b>{{ $assets->count() }}</b></h3>
    <div>
    @forelse ($assets as $a)
        <article><i aria-hidden="true"></i><h4>{{ $a->name }}</h4><p>{{ $a->type ?: '—' }}</p>
            <dl><div><dt>الكود / الوسم</dt><dd class="mono">{{ $a->code ?: ($a->tag ?: '—') }}</dd></div>
                <div><dt>الرقم التسلسلي</dt><dd class="mono">{{ $a->serial ?: '—' }}</dd></div>
                <div><dt>الموقع</dt><dd>{{ $a->station_id ? ($stationNames[$a->station_id] ?? '—') : '—' }}</dd></div></dl>
            @if ($a->status)<span class="bdg {{ hub_tone($a->status) }}">{{ $a->status }}</span>@endif</article>
    @empty
        <p class="nil">لا عهدة مسجَّلة باسمك الآن — إن سلّمك أحدٌ جهازاً فاطلب تسجيلَه ليكون العهدُ موثَّقاً.</p>
    @endforelse
    </div>
</section>

@if ($moves->count())
<section class="pe-trail">
    <h3>سجلُّ حركات عهدتي</h3>
    <ol>@foreach ($moves as $mv)
        <li><time class="mono">{{ \Illuminate\Support\Str::of((string) $mv->at)->limit(10, '') }}</time><div><b>{{ $mv->action }}</b> {{ $moveNames[$mv->asset_id] ?? 'أصل' }}@if ($mv->note)<small>{{ $mv->note }}</small>@endif</div></li>
    @endforeach</ol>
</section>
@endif

@endsection
