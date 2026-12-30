{{-- صفحةُ المهمّة: إسنادُها إلى موظفٍ رقميّ، وجولاتُه عليها. المتغيّر: $row --}}
@php
    $wfMe = auth()->user();
    $wfOn = $wfMe && \App\Support\Platform\SchemaCache::hasTable('ai_deployments') && ! hub_is_client($wfMe);
    $wfRuns = $wfOn ? \App\Support\Ai\Workforce\Board::ofTask($wfMe, (string) $row->id) : [];
    $wfHis = $wfOn && filled($row->assignee_deployment_id);
    $wfWho = $wfOn && ! $wfHis ? \App\Support\Ai\Workforce\Orders::whoCanTake($wfMe, $row) : [];
@endphp
@if ($wfHis || $wfRuns)
<section class="ai-form" aria-labelledby="wf-t"><h3 id="wf-t">عمل الموظف الرقمي</h3>
    @foreach ($wfRuns as $r)@if ($loop->index === 1)<details class="tk-more"><summary>الجولات السابقة</summary>@endif
        @include('ai.workforce._run', ['r' => $r])
        @if ($loop->last && $loop->index >= 1)</details>@endif @endforeach
    @if ($wfHis && ! hub_is_closed($row->status) && hub_can($wfMe, 'tasks', 'e') && ! hub_needs_approval($wfMe, 'tasks', 'e'))
    <form method="POST" action="{{ route('ai.workforce.take', $row->id) }}">@csrf<button class="btn ghost sm">اسحب المهمة منه</button></form>@endif
</section>
@endif
@if ($wfWho)
<details class="wf-do"><summary class="btn ghost sm">🤖 أسندها إلى موظف رقمي</summary>
    @foreach ($wfWho as $id => $n)<form method="POST" action="{{ route('ai.workforce.give', $id) }}">@csrf<input type="hidden" name="task" value="{{ $row->id }}"><button class="btn sm">{{ $n }}</button></form>@endforeach</details>
@endif
