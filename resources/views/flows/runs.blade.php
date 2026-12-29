@extends('layouts.app')
@section('title', 'سجل تشغيل — ' . $flow->name)
@section('content')
@component('partials.pagehead', ['icon' => '🪄', 'title' => $flow->name, 'sub' => 'كل مرّة عمل فيها المسار: على أي سجل، وأي إجراء نجح أو تعثّر ولماذا.',
                                 'back' => route('flows.index'), 'backLabel' => 'المسارات'])
    <a class="btn sm" href="{{ route('flows.edit', $flow->id) }}">✏️ تعديل المسار</a>
    <a class="btn sm" href="{{ route('flows.sandbox', $flow->id) }}">🧪 جرّبه بلا تنفيذ</a>
@endcomponent
@php $last = $runs?->first(); $mark = $last ? array_map(fn ($s) => $s['ok'] ? 'ok' : 'bad', (array) $last->steps) : []; @endphp
<div class="card"><h3>آخر تشغيل على الخريطة</h3>@include('lds.flowmap', ['flow' => $flow, 'mark' => $mark])</div>
<div class="card pad0">
    <div class="tblwrap"><table class="tbl">
        <thead><tr><th>الوقت</th><th>النتيجة</th><th>السجل</th><th>الإجراءات</th><th>المدة</th></tr></thead>
        <tbody>
        @forelse ($runs ?? [] as $run)
            <tr>
                <td class="mono">{{ $run->created_at?->format('Y-m-d H:i:s') }}</td>
                <td><span class="bdg {{ ['ok' => 'ok', 'partial' => 'wn', 'failed' => 'bad'][$run->status] ?? 'g' }}">{{ \App\Support\Platform\FlowMonitor::LABELS[$run->status] ?? $run->status }}</span></td>
                <td><a href="{{ route('m.show', [$run->module, $run->record_id]) }}">{{ $def['label'] ?? $run->module }} ←</a></td>
                <td>@foreach ((array) $run->steps as $s)<div>{{ $s['ok'] ? '✅' : '❌' }} {{ ['notify' => 'إشعار', 'tg' => 'تلجرام', 'mail' => 'بريد', 'task' => 'مهمة', 'set' => 'تعيين حقل'][$s['type']] ?? $s['type'] }}
                    @if (! empty($s['error']))<span class="sub txt-bad">{{ $s['error'] }}</span>@endif</div>@endforeach</td>
                <td class="mono">{{ $run->ms }} ms</td>
            </tr>
        @empty
            @include('partials.empty', ['colspan' => 5, 'text' => 'لم يعمل هذا المسار منذ بدأ التسجيل. جرّبه على سجل حقيقي من «جرّبه بلا تنفيذ».', 'icon' => '⏳'])
        @endforelse
        </tbody>
    </table></div>
</div>
@if ($runs){{ $runs->links('partials.pagination_simple') }}@endif
@endsection
