{{-- نسخُ إجراءِ العمل أو خطّةِ الاستمرارية — يتوقّع $row (السياسة) محكومةً بـ`Written::governed` --}}
@php
    use App\Support\Insights\Duties\{PlanBook, Written};
    use App\Support\Platform\Counted;
    $wrU = auth()->user();
    $wrPlan = $row->cat === Written::PLAN;
    $wrSee = hub_field_mode($wrU, 'policies', 'body') !== 'hide';
    $wrAll = Written::versions($row);
    $wrLive = $wrAll->firstWhere('state', 'in_force');
    $wrOpen = $wrAll->first(fn ($v) => in_array($v->state, ['draft', 'waiting'], true));
    $wrWrite = ! $row->trashed() && Written::mayWrite($wrU, $row);
    $wrOk = $wrOpen && ! $row->trashed() && Written::mayApprove($wrU, $row, $wrOpen);
    $wrNo = $wrOk ? Written::whyNotApprove($wrU, $wrOpen) : null;   // يعيدها إلى كاتبها ولا يعتمدها
    $wrOwn = $wrOpen && Written::wrote($wrU, $wrOpen);
    $wrTo = route('compliance.written', $row->id);
    $wrNames = \App\Models\User::withTrashed()->whereIn('id', $wrAll->flatMap(fn ($v) => [...(array) $v->writers, $v->approved_by])->filter()->unique()->values())->pluck('name', 'id');
    $wrBy = fn ($v) => collect((array) $v->writers)->map(fn ($i) => $wrNames[$i] ?? '—')->implode('، ');
    $wrBook = $wrPlan ? PlanBook::one($wrU, $row) : null;
    $wrDeps = $wrPlan && $wrWrite ? \App\Http\Controllers\Web\ComplianceController::depsOf($wrU, $row) : collect();
    $wrF = (array) (($wrOpen ?? $wrLive)->facts ?? []);
@endphp
<section class="wq-box" id="written"><h4>{{ $wrPlan ? 'خطّةُ الاستمرارية' : 'نسخُ الإجراء' }}</h4>
@if (! $wrLive)<p class="wq-say wn">@if ($row->status === 'سارية')مكتوبٌ «سارية»، {{ Written::CLAIMED }}. نصُّه ورقمُه لا يتغيّران إلا بنسخةٍ يكتبها شخصٌ ويعتمدها غيرُه.@else لا نسخةَ معتمدة بعد.@endif</p>
@else<p class="wq-say {{ $wrBook ? PlanBook::TONES[$wrBook['state']] : 'ok' }}"><b>النسخةُ {{ $wrLive->number }} نافذة</b> منذ <span class="mono">{{ $wrLive->approved_at?->toDateString() }}</span>. اعتمدها {{ $wrNames[$wrLive->approved_by] ?? '—' }}@if ($wrLive->owner_exception) (كتبها المالكُ واعتمدها استثناءً)@endif.@if ($wrBook) {{ PlanBook::STATES[$wrBook['state']] }}@if ($wrBook['due'])، {{ $wrBook['days'] < 0 ? 'وكان موعدُ التمرين' : 'والتمرينُ القادم' }} <span class="mono">{{ $wrBook['due'] }}</span>@endif.@endif</p>@endif
@if ($wrBook && $wrLive)
<dl class="wq-facts"><div><dt>تغطّي</dt><dd>{{ $wrBook['covers'] ?? '•••' }}</dd></div><div><dt>زمن التعافي المستهدف</dt><dd>{{ $wrBook['rto_hours'] === null ? '—' : Counted::of($wrBook['rto_hours'], 'hour') }}</dd></div>
    <div><dt>أقصى فقدٍ للبيانات</dt><dd>{{ $wrBook['rpo_hours'] === null ? 'لم يُكتب' : Counted::of($wrBook['rpo_hours'], 'hour') }}</dd></div><div><dt>تُتمرَّن كلَّ</dt><dd>{{ $wrBook['every_days'] === null ? '—' : Counted::of($wrBook['every_days'], 'day') }}</dd></div>
    <div><dt>تعتمد على</dt><dd>@forelse ($wrBook['deps'] as $x)<a href="{{ route('m.show', ['deps', $x['id']]) }}">{{ $x['title'] }}</a>@if ($x['slower']) <small class="txt-bad">(تعافيها {{ Counted::of($x['rto_hours'], 'hour') }})</small>@endif{{ $loop->last ? '' : '، ' }}@empty{{ $wrBook['deps_hidden'] ? '' : 'لم يُربط شيء' }}@endforelse @if ($wrBook['deps_hidden']) و{{ $wrBook['deps_hidden'] }} لا تظهر لحسابك@endif</dd></div></dl>
@if ($wrBook['slower'])<p class="wq-say bad">زمنُ التعافي المستهدف أقصرُ من تعافي ما تعتمد عليه. فلا يتحقّق وحدَه.</p>@endif
@endif
@if ($wrOpen && $wrSee)
<div><p><b>النسخة {{ $wrOpen->number }}</b> <span class="bdg wn">{{ Written::STATES[$wrOpen->state] }}</span> كتبها {{ $wrBy($wrOpen) }}</p>
    @if ($wrOpen->changed)<p>ما تغيّر: {{ $wrOpen->changed }}</p>@endif
    @if ($wrOpen->returned_why && $wrOpen->state === 'draft')<p class="wq-say wn">أُعيدت: {{ $wrOpen->returned_why }}</p>@endif
    <div class="cb-body">{{ $wrOpen->body }}</div>
    @if ($wrPlan)<p class="wq-nil">تغطّي {{ $wrF['covers'] ?? '—' }}، والتعافي خلال {{ isset($wrF['rto_hours']) ? Counted::after((int) $wrF['rto_hours'], 'hour') : '—' }}، وتُتمرَّن كلَّ {{ isset($wrF['every_days']) ? Counted::of((int) $wrF['every_days'], 'day') : '—' }}، وتعتمد على {{ count((array) ($wrF['deps'] ?? [])) }} من الاعتماديّات.</p>@endif
    @if ($wrNo)<p class="wq-nil">{{ $wrNo }}</p>@endif
    @if ($wrOk)<div class="wq-do">@unless ($wrNo)<form method="POST" action="{{ $wrTo }}">@csrf<input type="hidden" name="do" value="approve"><input type="hidden" name="seen" value="{{ $wrOpen->seen() }}"><button class="btn p" data-confirm="{{ $wrOwn ? 'أنت كاتبُ هذه النسخة. اعتمادُها استثناءٌ للمالك يُسجَّل. تعتمدها؟' : 'اعتماد النسخة ' . $wrOpen->number . '؟ تصير نافذةً ولا تُعدَّل بعدها.' }}">اعتمد النسخة</button></form>@endunless
        <details class="wq-more"><summary>أعدها إلى كاتبها</summary><form method="POST" action="{{ $wrTo }}" class="wq-invite">@csrf<input type="hidden" name="do" value="return"><label>السبب<input class="inp" name="why" maxlength="500" required></label><button class="btn">أعدها</button></form></details></div>
    @elseif ($wrOpen->state === 'waiting')<p class="wq-nil">{{ $wrOwn ? 'كتبتَها أنت، فيعتمدها شخصٌ آخر.' : 'يعتمدها من يملك صلاحيةَ الاعتماد غيرُ كاتبها.' }}</p>
    @elseif ($wrWrite)<div class="wq-do"><form method="POST" action="{{ $wrTo }}">@csrf<input type="hidden" name="do" value="send"><button class="btn p">أرسلها للاعتماد</button></form></div>@endif
</div>
@elseif ($wrOpen)<p class="wq-nil">وله نسخةٌ {{ Written::STATES[$wrOpen->state] }}. نصُّها محجوبٌ عن حسابك.</p>@endif
@if ($wrWrite)
<details class="wq-more" @if ($errors->hasAny(['body', 'covers', 'rto_hours', 'rpo_hours', 'every_days', 'deps'])) open @endif><summary>{{ $wrOpen ? 'عدّل المسودة' : 'اكتب نسخةً جديدة' }}</summary><form method="POST" action="{{ $wrTo }}" class="cb-form">@csrf<input type="hidden" name="do" value="write">@if ($wrOpen)<input type="hidden" name="seen" value="{{ $wrOpen->seen() }}">@endif
    <label>النصّ<textarea class="inp" name="body" rows="9" maxlength="60000" required>{{ old('body', $wrOpen?->body ?? $wrLive?->body ?? $row->body) }}</textarea></label>
    @if ($wrPlan)<div class="wq-invite"><label>تغطّي أيَّ خدمةٍ أو عملية<input class="inp" name="covers" maxlength="300" value="{{ old('covers', $wrF['covers'] ?? '') }}" required></label><label>زمن التعافي (ساعات)<input class="inp mono" type="number" name="rto_hours" min="1" max="8760" value="{{ old('rto_hours', $wrF['rto_hours'] ?? '') }}"></label>
        <label>أقصى فقدٍ للبيانات (ساعات)<input class="inp mono" type="number" name="rpo_hours" min="0" max="8760" value="{{ old('rpo_hours', $wrF['rpo_hours'] ?? '') }}"></label><label>تُتمرَّن كلَّ (أيّام)<input class="inp mono" type="number" name="every_days" min="1" max="1825" value="{{ old('every_days', $wrF['every_days'] ?? '') }}"></label></div>
        @if ($wrDeps->isNotEmpty())<fieldset class="cb-week"><legend>تعتمد على</legend>@foreach ($wrDeps as $id => $x)<label class="chk"><input type="checkbox" name="deps[]" value="{{ $id }}" @checked(in_array((string) $id, (array) old('deps', $wrF['deps'] ?? []), true))> {{ $x }}</label>@endforeach</fieldset>@else<p class="wq-nil">لا اعتماديّاتٍ مسجَّلةٌ لمشاريع هذه الشركة تراها.</p>@endif @endif
    <label>ما تغيّر عن السابقة<input class="inp" name="changed" maxlength="500" value="{{ old('changed', $wrOpen?->changed) }}"></label><button class="btn p">احفظ المسودة</button></form></details>
@endif
@if ($wrPlan && $wrLive)
@php $wrEx = \App\Models\ContinuityExercise::query()->where('policy_id', $row->id)->orderByDesc('day')->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get(); $wrTasks = hub_can($wrU, 'tasks', 'v'); @endphp
<h4 class="cb-h">التمارين</h4>
@forelse ($wrEx as $x)@php $x = PlanBook::shape($x, isset($wrLive->facts['rto_hours']) ? (int) $wrLive->facts['rto_hours'] : null, $wrSee); $t = $wrTasks ? PlanBook::task($x['id']) : null; $t = $t && hub_scope(\App\Models\Task::query(), 'tasks')->whereKey($t->id)->exists() ? $t : null; @endphp
<div class="cb-ex"><b><span class="mono">{{ $x['day'] }}</span> {{ $x['kind_label'] }}</b> <span class="bdg {{ ['passed' => 'ok', 'partly' => 'wn', 'failed' => 'bad'][$x['outcome']] }}">{{ $x['outcome_label'] }}</span>
    <small class="sub">على النسخة {{ $x['version'] }}@if ($x['took_minutes'] !== null)، عاد العملُ خلال {{ Counted::after($x['took_minutes'], 'minute') }}@if ($x['in_time'] !== null)، {{ $x['in_time'] ? 'ضمن المستهدف' : 'أبطأ من المستهدف' }}@endif @endif</small>
    @if ($x['found'])<p>{{ $x['found'] }}</p>@endif @if ($t)<a href="{{ route('m.show', ['tasks', $t->id]) }}">مهمّتُه: {{ $t->status }}</a>@endif</div>
@empty<p class="wq-nil">لم تُتمرَّن بعد.</p>@endforelse
@if (! $row->trashed() && PlanBook::mayRecord($wrU, $row))
<details class="wq-more" @if ($errors->hasAny(['day', 'kind', 'outcome', 'took_minutes', 'found', 'open_task', 'assignee_id'])) open @endif><summary>سجّل تمريناً</summary><form method="POST" action="{{ $wrTo }}" class="cb-form">@csrf<input type="hidden" name="do" value="exercise">
    <div class="wq-invite"><label>اليوم<input class="inp mono" type="date" name="day" min="{{ PlanBook::recordFrom($row) }}" max="{{ today()->toDateString() }}" value="{{ old('day', today()->toDateString()) }}" required></label><label>النوع<select class="inp" name="kind">@foreach (PlanBook::KINDS as $k => $x)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $x }}</option>@endforeach</select></label>
    <label>النتيجة<select class="inp" name="outcome">@foreach (PlanBook::OUTCOMES as $k => $x)<option value="{{ $k }}" @selected(old('outcome') === $k)>{{ $x }}</option>@endforeach</select></label><label>عاد العملُ خلال (دقائق)<input class="inp mono" type="number" name="took_minutes" min="1" value="{{ old('took_minutes') }}"></label></div>
    <label>ما كشفه<textarea class="inp" name="found" rows="3" maxlength="5000">{{ old('found') }}</textarea></label>
    @if (hub_can($wrU, 'tasks', 'a'))<label class="chk"><input type="checkbox" name="open_task" value="1" @checked(old('open_task'))> افتح مهمّةً لما كشفه</label><label>المسؤولُ عنها<select class="inp" name="assignee_id"><option value="">بلا مسؤول الآن</option>@foreach (\App\Support\Insights\Sales\SalesFollowUp::assignable((string) $row->company_id) as $id => $n)<option value="{{ $id }}" @selected(old('assignee_id') === $id)>{{ $n }}</option>@endforeach</select></label>@endif
    <button class="btn p">سجّل النتيجة</button></form></details>@endif
@endif
@if (($wrOld = $wrAll->where('state', 'replaced'))->isNotEmpty() && $wrSee)<details class="wq-more"><summary>{{ Counted::of($wrOld->count(), 'version') }} سابقة</summary>@foreach ($wrOld as $v)<div><p><b>النسخة {{ $v->number }}</b>، كتبها {{ $wrBy($v) }} واعتمدها {{ $wrNames[$v->approved_by] ?? '—' }} في <span class="mono">{{ $v->approved_at?->toDateString() }}</span></p><div class="cb-body">{{ $v->body }}</div></div>@endforeach</details>@endif
@if ($errors->any())<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
</section>
