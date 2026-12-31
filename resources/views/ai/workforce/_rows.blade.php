{{-- صفوفُ عملٍ. المتغيّرات: $rows (Board::row) --}}
<ul class="wf-runs">@foreach ($rows as $r)<li><span class="bdg {{ in_array($r['state'], ['review', 'blocked'], true) ? 'wn' : '' }}">{{ $r['state_label'] }}</span>
    <div>@if ($r['task_id'])<a href="{{ route('m.show', ['tasks', $r['task_id']]) }}#run-{{ $r['run_id'] }}">{{ $r['title'] ?? 'مهمة عنوانها محجوب عنك' }}</a>@elseif ($r['run_id'])مهمة لا تراها@else{{ $r['title'] }}@endif
        <small><a href="{{ route('ai.workforce.show', $r['deployment_id']) }}">{{ $r['name'] }}</a>@if ($r['why']). {{ $r['why'] }}@endif</small></div>
    <small class="mono ltr">{{ $r['at'] ? \Illuminate\Support\Carbon::parse($r['at'])->setTimezone(\App\Support\Platform\BusinessDate::tz())->format('Y-m-d H:i') : '' }}</small></li>@endforeach</ul>
