@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'مركز الابتكار')
@section('content')
<div class="tk-top"><h2>مركز الابتكار</h2><p>{{ $noIce ? 'الأحدث أولاً. درجة ICE محجوبة عن دورك.' : ($chances !== null ? 'الأعلى درجةً أولاً: التقديرُ وورقةُ الجدوى والدليل، بأوزانٍ معتمدة' : 'الأعلى درجةً أولاً: الأثر × الثقة × سهولة التنفيذ') }}</p>
    @if ($canChances)<a class="btn ghost sm" href="{{ route('innovation', $chances !== null ? ['by' => 'ice'] : []) }}">{{ $chances !== null ? 'رتّبها بـICE' : 'رتّبها بأوراق الجدوى' }}</a>@endif
    <a class="btn ghost sm" href="{{ route('m.index', 'ideas') }}">📋 كل الأفكار</a>
    @if (hub_can(auth()->user(), 'ideas', 'a'))
        <a class="btn p sm" href="{{ route('m.create', 'ideas') }}">＋ فكرة جديدة</a>
    @endif
</div>

@include('partials.lens', ['lensModules' => ['ideas']])

{{-- القمع: من فكرةٍ إلى مشروع --}}
<ol class="in-path">
    <li><b>{{ $pulse['n'] }}</b><span>💡 الأفكار</span><small>{{ $pulse['q90'] }} خلال ٩٠ يوماً</small></li>
    <li><b>{{ $pulse['scored'] === null ? 'محجوب' : $pulse['scored'] . '/' . $pulse['n'] }}</b><span>📐 مقيَّمة</span><small>غير المقيَّمة لا تترتّب</small></li>
    <li class="end"><b>{{ $pulse['promoted'] ?? 'محجوب' }}</b><span>🚀 صارت مشاريع</span><small>{{ $pulse['promoted'] === null ? FieldMask::TEXT : ($pulse['n'] ? (int) round($pulse['promoted'] / $pulse['n'] * 100) : 0) . '٪ من الأفكار' }}</small></li>
</ol>

<div class="in-garden">
@forelse ($ideas as $i)
    @php $ch = $chances[$i->id] ?? null; $mark = $chances !== null ? ($ch['score'] ?? null) : $i->ice; @endphp
    <article class="in-idea {{ $mark === null && ! $noIce ? 'raw' : '' }} {{ $loop->first && $mark !== null ? 'top' : '' }}">
        @if ($chances !== null)<div class="in-score"><b>{{ $mark ?? '—' }}</b><span>{{ $mark !== null ? 'من 100' : 'بلا درجة' }}</span></div>
        @else<div class="in-score" title="الأثر × الثقة × السهولة"><b>{{ $i->ice ?? '—' }}</b><span>ICE</span></div>@endif
        <h3><a href="{{ route('m.show', ['ideas', $i->id]) }}">{{ \Illuminate\Support\Str::limit(FieldMask::title('ideas', $i), 60) }}</a></h3>
        @if ($i->problem)<p>{{ \Illuminate\Support\Str::limit($i->problem, 110) }}</p>@endif
        @if ($i->ice !== null)
            {{-- ثلاثُ أوراقٍ بطول درجاتها --}}
            <div class="in-leaf"><span style="--v:{{ (int) $i->impact }}">الأثر {{ $i->impact }}</span><span style="--v:{{ (int) $i->confidence }}">الثقة {{ $i->confidence }}</span><span style="--v:{{ (int) $i->ease }}">السهولة {{ $i->ease }}</span></div>
        @elseif ($noIce)
            <p class="tk-hint">درجة التقييم محجوبة عن دورك</p>
        @elseif ($chances === null)
            <p class="tk-hint">⚠️ غير مقيَّمة — أضف الأثر والثقة والسهولة لتترتّب</p>
        @endif
        @if ($ch && $ch['missing'])<p class="tk-hint">الناقص: {{ implode('، ', $ch['missing']) }}</p>@endif
        <div class="dl-tags">
            @if ($i->cat)<span class="bdg">{{ $i->cat }}</span>@endif
            @if ($i->status)<span class="bdg {{ hub_tone($i->status) }}">{{ $i->status }}</span>@endif
            @if ($i->project_id)<a class="bdg ok" href="{{ route('m.show', ['projects', $i->project_id]) }}">🚀 صار مشروعاً</a>@endif
            @if (($atts[$i->id] ?? 0))<span class="bdg" title="صور وملفات مرفقة">📎 {{ $atts[$i->id] }}</span>@endif
        </div>
        <footer>
            @if ($i->by_id && isset($byUsers[$i->by_id]))<span>اقترحها <b>{{ $byUsers[$i->by_id] }}</b></span>@endif
            @if (! $i->project_id && in_array($i->status, ['معتمدة', 'قيد التقييم'], true) && ! FieldMask::hidden('ideas', [...\App\Http\Controllers\Web\InnovationController::CARRIED, 'projectId']) && hub_can(auth()->user(), 'projects', 'a') && hub_can(auth()->user(), 'ideas', 'e'))
                <form method="POST" action="{{ route('ideas.promote', $i->id) }}"
                      data-confirm="ترقية «{{ \Illuminate\Support\Str::limit($i->title, 40) }}» إلى مشروع؟">
                    @csrf<button class="btn p sm">🚀 رقِّ لمشروع</button>
                </form>
            @else
                <a class="btn ghost sm" href="{{ route('m.show', ['ideas', $i->id]) }}">افتح الفكرة ←</a>
            @endif
        </footer>
    </article>
@empty
    @include('partials.empty', ['icon' => '💡', 'text' => 'لا أفكار بعد — سجّل أول فكرة وقيّمها بالأثر والثقة والسهولة لتبدأ الترتيب'])
@endforelse
</div>

@if (count($contributors))
    <section class="in-people">
        <h3>مساهمو الابتكار <span>{{ $pulse['people'] }} يقترحون</span></h3>
        <ol>
        @foreach ($contributors as $c)
            <li><span class="cv-ava {{ 'h-' . \App\Support\Platform\Modules\Face::hue($c['name']) }}"><span>{{ mb_substr($c['name'], 0, 1) }}</span></span>
                <b>{{ $c['name'] }}</b>@if ($c['score'] !== null)<em title="درجة الإسهام">{{ $c['score'] }}</em>@endif
                <small>{{ $c['n'] }} فكرة @if ($c['promoted'])، {{ $c['promoted'] }} صارت مشاريع @endif @if ($c['ice'])، متوسط ICE {{ $c['ice'] }} @endif @if ($c['recent'])، {{ $c['recent'] }} حديثة@endif</small></li>
        @endforeach
        </ol>
    </section>
@endif

@if ($ideas->count())
    @if ($chances !== null)@include('strategy._weights')@endif
    <details class="tk-more"><summary>كيف تُحسب {{ $chances !== null ? 'درجة ICE' : 'الدرجات' }}؟</summary>
        <p><b>ICE = الأثر × الثقة × سهولة التنفيذ</b>، كلٌّ من ١ إلى ١٠. @unless ($noIce) {{ $scored }} من {{ $ideasN }} فكرة مقيَّمة، و<b>غير المقيَّمة تنزل للأسفل</b>. @endunless</p>
        <p>الإسهام = عددُ الأفكار + <b>ما وصل منها إلى التنفيذ (بثلاثة أضعاف)</b> + متوسط جودتها، ويظهر في <b>ملف</b> كل موظف.</p>
        <p>الترقيةُ إلى مشروع ترث العنوان والمشكلة والوصف وتربطهما. والصور والملفات تُرفع من صفحة الفكرة.</p>
    </details>
@endif
@endsection
