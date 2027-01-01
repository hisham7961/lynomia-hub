@extends('layouts.app')
@section('title', 'سجل تشغيل — ' . $flow->name)
@section('content')
@component('partials.pagehead', ['icon' => '🪄', 'title' => $flow->name, 'sub' => 'كل مرّة عمل فيها المسار: على أي سجل، وأي إجراء نجح أو تعثّر ولماذا.',
                                 'back' => route('flows.index'), 'backLabel' => 'المسارات'])
    <a class="btn sm" href="{{ route('flows.edit', $flow->id) }}">✏️ تعديل المسار</a>
    <a class="btn sm" href="{{ route('flows.sandbox', $flow->id) }}">🧪 جرّبه بلا تنفيذ</a>
@endcomponent
@php $last = $runs?->first(); $mark = $last ? array_map(fn ($s) => $s['ok'] ? 'ok' : 'bad', (array) $last->steps) : []; @endphp
<section class="tc-last"><h3>{{ $last ? 'آخر تشغيل على المحطات' : 'محطات المسار' }}</h3>@include('flows._track', ['flow' => $flow, 'mark' => $mark])</section>
{{-- كلُّ تشغيلٍ سطرٌ على خطّ الزمن: نقاطُه إجراءاتُه، والمتعثّرُ منها يقول سببَه --}}
@php $rnDay = null; $rnMax = max(1, (int) ($runs?->max('ms') ?? 1)); @endphp
<ol class="tc-runs">
@forelse ($runs ?? [] as $run)
    @if (($d = $run->created_at?->format('Y-m-d')) !== $rnDay)<li class="day">{{ $d }}</li>@php $rnDay = $d; @endphp@endif
    <li class="{{ ['ok' => 't-ok', 'partial' => 't-wn', 'failed' => 't-bad'][$run->status] ?? 't-g' }}">
        <time>{{ $run->created_at?->format('H:i:s') }}</time>
        <div><b>{{ \App\Support\Platform\FlowMonitor::LABELS[$run->status] ?? $run->status }}</b> <a href="{{ route('m.show', [$run->module, $run->record_id]) }}">{{ $def['label'] ?? $run->module }}، افتح السجل</a>
            <ul>@foreach ((array) $run->steps as $s)<li class="{{ $s['ok'] ? 'good' : 'bad' }}">{{ ['notify' => 'إشعار', 'tg' => 'تلجرام', 'mail' => 'بريد', 'task' => 'مهمة', 'set' => 'تعيين حقل', 'digital' => 'موظف رقمي'][$s['type']] ?? $s['type'] }} {{ $s['ok'] ? 'نجح' : 'تعثّر' }}@if (! empty($s['error']))<small>{{ $s['error'] }}</small>@endif</li>@endforeach</ul></div>
        <span class="ms"><i aria-hidden="true" style="--w:{{ max(3, round($run->ms / $rnMax * 100)) }}%"></i>{{ $run->ms }} ms</span>
    </li>
@empty
    <li class="day">لم يعمل هذا المسار منذ بدأ التسجيل. جرّبه على سجل حقيقي من «جرّبه بلا تنفيذ».</li>
@endforelse
</ol>
@if ($runs){{ $runs->links('partials.pagination_simple') }}@endif
<script src="{{ asset('js/pages-tech.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
