@extends('layouts.app')
@section('title', 'اقتراحات الذكاء')
@section('content')
<div class="tk-top"><h2>اقتراحات الذكاء</h2><p>لا يتغيّر شيءٌ حتى تعتمده أنت</p> <span class="bdg i">🤖 ذكاء اصطناعي</span></div>

@if (! $enabled)
    <div class="note wn"><b>متوقّف</b> طابورُ الاقتراحات مطفأٌ من الإعدادات (ai.proposals).</div>
@endif

<div class="pp-page">
<div class="pp-stack">
@forelse ($items as $p)
    @include('ai.proposals._item', ['p' => $p, 'ev' => $evidence[$p->id] ?? [], 'title' => $titles[$p->module . ':' . $p->record_id] ?? null])
@empty
    @include('partials.empty', ['text' => 'لا اقتراحاتٍ تنتظر قرارك الآن.', 'icon' => '💡'])
@endforelse
</div>

@if ($accuracy)
    <aside class="pp-acc">
        <h3>دقّةُ الاقتراحات (آخر {{ \App\Support\Ai\Proposals\ProposalService::ACCURACY_WINDOW_DAYS }} يوماً)</h3>
        <ul>
            @foreach ($accuracy as $kind => $a)
                @php $n = $a['applied'] + $a['rejected']; @endphp
                <li><b>{{ \App\Support\Ai\Proposals\ProposalService::label($kind) }}</b>
                    <span class="ad-bal"><span aria-hidden="true">@if ($n)<i class="ok" style="--w:{{ round($a['applied'] * 100 / $n) }}%"></i><i class="no" style="--w:{{ round($a['rejected'] * 100 / $n) }}%"></i>@endif</span></span>
                    <small>اعتُمد {{ $a['applied'] }}، رُفض {{ $a['rejected'] }}</small>
                    @if ($a['disabled'])<span class="bdg bad">موقوفٌ آلياً</span>@else<span class="bdg ok">يعمل</span>@endif</li>
            @endforeach
        </ul>
        <p class="tk-hint">نوعٌ يُرفض {{ (int) (\App\Support\Ai\Proposals\ProposalService::DISABLE_RATIO * 100) }}٪ من قراراته أو أكثر (بعد {{ \App\Support\Ai\Proposals\ProposalService::DISABLE_MIN_DECISIONS }} قراراتٍ على الأقل) يتوقّف عن الاقتراح آلياً.</p>
    </aside>
@endif
</div>
@endsection
