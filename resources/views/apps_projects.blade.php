@extends('layouts.app')
@section('title', 'التطبيقات والمشاريع')
@section('content')
<div class="hero">
    <div>
        <h2>🔗 التطبيقات والمشاريع</h2>
        <div class="sub">
            كلُّ تطبيقٍ يتبع مشروعاً — وهنا يُقال أين انفرط الخيط
        </div>
    </div>
    @if (count($d['noProject']))
        <form method="POST" action="{{ route('appsprojects.fix') }}"
              data-confirm="ربط {{ count($d['noProject']) }} سجلاً بمشروع تطبيقه؟ لا يُمسّ أي سجلٍ كُتب مشروعه صراحةً.">
            @csrf<button class="btn p sm">🔗 اربط الناقص ({{ count($d['noProject']) }})</button>
        </form>
    @endif
</div>

@if ($d['blind'])
    @include('partials.empty', ['icon' => '🔒', 'text' => 'ربط التطبيق بمشروعه محجوب عن دورك، وهذه الصفحة كلها عنه.'])
@elseif ($d['unseen'])
    <p class="sub">لم تُفحَص وحداتٌ ربطُها محجوب عن دورك: {{ implode('، ', $d['unseen']) }}.</p>
@endif

{{-- التناقض أولاً: أحدهما خطأ ولا أحد يعلم أيّهما --}}
@if (count($d['conflict']))
<section class="tc-knots t-bad">
    <h3>مشروعٌ يخالف مشروع تطبيقه <b>{{ count($d['conflict']) }}</b><small>لا تُصلَح تلقائياً: أحد الحقلين خطأ، وتصحيحه قرارُ إنسان</small></h3>
    <ul>
        @foreach ($d['conflict'] as $c)
            <li>
                <span class="end"><small>المكتوب في السجل</small>{{ $c['have'] }}</span>
                <span class="mid"><a href="{{ route('m.show', [$c['module'], $c['id']]) }}">{{ \Illuminate\Support\Str::limit($c['title'], 46) }}</a><small>{{ $c['label'] }} · التطبيق: {{ $c['app'] }}</small></span>
                <span class="end"><small>مشروع التطبيق</small>{{ $c['want'] }}</span>
            </li>
        @endforeach
    </ul>
</section>
@endif

{{-- الناقص: يُعرف مشروعه من تطبيقه وتُرك فارغاً --}}
@if (count($d['noProject']))
<section class="tc-knots t-wn">
    <h3>سجلاتٌ لها تطبيق وبلا مشروع <b>{{ count($d['noProject']) }}</b><small>مشروعها معروفٌ من تطبيقها، لكن عدسة المشروع لا تراها</small></h3>
    <ul>
        @foreach (array_slice($d['noProject'], 0, 40) as $r)
            <li class="open">
                <span class="mid"><a href="{{ route('m.show', [$r['module'], $r['id']]) }}">{{ \Illuminate\Support\Str::limit($r['title'], 46) }}</a><small>{{ $r['label'] }} · التطبيق: {{ $r['app'] }}</small></span>
                <span class="end"><small>يُربط بـ</small>{{ $r['want'] }}</span>
            </li>
        @endforeach
    </ul>
    @if (count($d['noProject']) > 40)<p class="sub">يُعرض أول ٤٠ من {{ count($d['noProject']) }}.</p>@endif
</section>
@endif

{{-- لوحُ الوصل: كل مشروعٍ وما يتدلّى منه من تطبيقات --}}
@if (count($d['byProject']) || count($d['orphanApps']) || count($d['appless']))
<section class="tc-tie">
    <h3>كل مشروعٍ وتطبيقاته</h3>
    <ul>
        @foreach ($d['byProject'] as $p)
            <li><a class="pj" href="{{ route('m.show', ['projects', $p['id']]) }}">{{ $p['project'] }}<small>{{ count($p['apps']) }} تطبيق</small></a>
                <div>@foreach ($p['apps'] as $a)<a href="{{ route('m.show', ['apps', $a['id']]) }}">{{ $a['name'] }}@if ($a['platform'])<small>{{ $a['platform'] }}</small>@endif</a>@endforeach</div></li>
        @endforeach
        {{-- مشروعٌ منتَجُه تطبيق ولا ملفَّ تطبيقٍ له --}}
        @foreach ($d['appless'] as $p)
            <li class="loose"><a class="pj" href="{{ route('m.show', ['projects', $p['id']]) }}">{{ $p['name'] }}<small class="mono">{{ \Illuminate\Support\Str::limit($p['link'], 44) }}</small></a>
                <div><span>له رابط إنتاجٍ أو متجر وبلا ملفِّ تطبيق
                    @if (hub_can(auth()->user(), 'apps', 'a'))
                        <a class="btn ghost xs" href="{{ route('m.create', ['apps', 'projectId' => $p['id']]) }}">＋ ملف تطبيق</a>
                    @endif</span></div></li>
        @endforeach
        {{-- تطبيقٌ يتيم --}}
        @if (count($d['orphanApps']))
            <li class="loose"><span class="pj">بلا مشروع<small>{{ count($d['orphanApps']) }} تطبيقات لا تصعد إلى أي مجموع</small></span>
                <div>@foreach ($d['orphanApps'] as $a)<a href="{{ route('m.show', ['apps', $a['id']]) }}">{{ $a['name'] }}<small>{{ $a['platform'] }}@if ($a['status']) · {{ $a['status'] }}@endif</small></a>@endforeach</div></li>
        @endif
    </ul>
</section>
@endif

@if (! $d['blind'] && ! $d['unseen'] && ! count($d['conflict']) && ! count($d['noProject']) && ! count($d['orphanApps']) && ! count($d['appless']))
    @include('partials.empty', ['icon' => '✅', 'text' => 'لا التباس: كل تطبيقٍ تحت مشروعه، وكل سجلٍّ مربوطٍ بتطبيقٍ يحمل مشروعه نفسه.'])
@endif
@endsection
