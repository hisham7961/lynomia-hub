{{-- صفحةُ المهمّة: جولاتُ الموظف الرقمي عليها ثم اقتراحُه، أو إسنادُها إليه. المتغيّرات: $w (Board::panel)، $follow (اقتراحاتٌ يملك القارئُ قرارَها)، $row --}}
@if ($w['his'] || $w['runs'])
<section class="ai-form" aria-labelledby="wf-t"><h3 id="wf-t">عمل الموظف الرقمي</h3>
    @if ($wfAbout = \App\Support\Ai\Workforce\Voices::about(auth()->user(), (string) $row->id))<p class="tk-hint">{{ $wfAbout['module'] === 'meetings' ? 'ورقة لاجتماع' : 'رأي في قرار' }}: <a href="{{ route('m.show', [$wfAbout['module'], $wfAbout['id']]) }}#voices">{{ $wfAbout['title'] }}</a>@if ($wfAbout['question']) — {{ $wfAbout['question'] }}@endif</p>@endif
    @foreach ($w['runs'] as $r)@if ($loop->index === 1)<details class="tk-more wf-more"><summary>الجولات السابقة</summary>@endif
        @include('ai.workforce._run', ['r' => $r])
        @if ($loop->last && $loop->index >= 1)</details>@endif @endforeach
    @if ($w['take'])
    <form method="POST" action="{{ route('ai.workforce.take', $row->id) }}">@csrf<button class="btn ghost sm">اسحب المهمة منه</button></form>@endif
</section>
{{-- قرارُ المسودة أوّلاً: ما دام ينتظر فاعتمادُ الاقتراح زرٌّ ثانويّ --}}
@foreach ($follow as $p)@include('ai.proposals._item', ['p' => $p, 'ev' => [], 'second' => collect($w['runs'])->contains('can_decide', true)])@endforeach
@endif
@if ($w['who'])
<details class="wf-do"><summary class="btn ghost sm">🤖 أسندها إلى موظف رقمي</summary>
    @foreach ($w['who'] as $id => $n)<form method="POST" action="{{ route('ai.workforce.give', $id) }}">@csrf<input type="hidden" name="task" value="{{ $row->id }}"><button class="btn sm">{{ $n }}</button></form>@endforeach</details>
@endif
