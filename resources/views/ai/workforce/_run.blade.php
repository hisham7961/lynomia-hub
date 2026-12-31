{{-- جولةٌ واحدة: مسودتُها ومصادرُها وقرارُها. المتغيّرات: $r (Board::run) --}}
<article class="wf-run" id="run-{{ $r['id'] }}">
    <header><span class="bdg i">🤖 موظف رقمي</span> <b>{{ $r['deployment']['name'] ?? '' }}</b> <small>{{ $r['deployment']['role_label'] ?? '' }}، الجولة {{ $r['round'] }}</small>
        <span class="bdg {{ ['review' => 'wn', 'blocked' => 'bad', 'held' => 'wn', 'accepted' => 'ok'][$r['state']] ?? '' }}">{{ $r['state_label'] }}</span></header>
    @if ($r['note'])<p class="tk-hint">طُلب منه إصلاح: {{ $r['note'] }}</p>@endif
    @if ($r['why'])<p>{{ $r['why'] }}</p>@endif
    @if ($r['hidden'])<p class="tk-hint">كتب مسودة من مصادر لا تراها أو لم تعد متاحة، فلا تُعرض لك.</p>@endif
    @if ($r['draft'] !== null)
        @if ($r['caveat'])<p class="wf-warn">⚠️ {{ $r['caveat'] }}</p>@endif
        @if ($r['figures_until'])<p class="tk-hint">الأرقام حتى <span class="mono ltr">{{ $r['figures_until'] }}</span></p>@endif
        <div class="wf-text">{!! str_replace(\App\Support\Ai\Workforce\Mind::NO_SOURCE, '<mark>بلا مصدر</mark>', e($r['draft'])) !!}</div>
        <ol class="wf-from" aria-label="المصادر">@foreach ($r['sources'] as $s)<li>#{{ $s['n'] }} @if ($s['url'])<a href="{{ $s['url'] }}">{{ $s['label'] }}</a>@else{{ $s['label'] }}@endif</li>@endforeach</ol>
    @endif
    @if ($r['followup'] && ($r['followup']['state'] !== 'open' || ! $r['can_decide']))<p class="tk-hint">اقترح متابعة: {{ $r['followup']['title'] }}@if ($r['followup']['why']) — {{ $r['followup']['why'] }}@endif ({{ $r['followup']['state_label'] }}@if ($r['followup']['task_id']): <a href="{{ route('m.show', ['tasks', $r['followup']['task_id']]) }}">افتحها</a>@endif)</p>@endif
    @if ($r['decided_by'])<p class="tk-hint">{{ $r['state'] === 'accepted' ? 'قبلها' : 'أعادها' }} {{ $r['decided_by'] }}@if ($r['fault'])، {{ $r['fault'] }}@endif @if ($r['decision_note'] && $r['draft'] !== null): {{ $r['decision_note'] }}@endif</p>@endif
    @if ($v = $r['review'])
        @if ($v['verdict'])<p class="{{ $v['verdict'] === 'ok' ? 'tk-hint' : 'wf-warn' }}">راجعها {{ $v['by'] }}: {{ $v['verdict_label'] }}@if ($v['fault'])، {{ $v['fault'] }}@endif @if ($v['note']). {{ $v['note'] }}@endif</p>@endif
        @if ($v['waits'] && ! $v['can'])<p class="tk-hint">{{ $v['waits'] }}</p>@endif
        @if ($v['can'])<details class="wf-do" @if ($v['needed']) open @endif><summary class="btn ghost">راجعها مراجعة مستقلة</summary><form method="POST" action="{{ route('ai.workforce.review', $r['id']) }}">@csrf
            <select class="inp" name="verdict" aria-label="نتيجة المراجعة">@foreach (\App\Support\Ai\Workforce\Reviews::VERDICTS as $k => $w)<option value="{{ $k }}">{{ $w }}</option>@endforeach</select>
            <select class="inp" name="fault" aria-label="نوع العيب"><option value="">بلا عيب</option>@foreach (\App\Support\Ai\Workforce\Reviews::FAULTS as $k => $w)<option value="{{ $k }}">{{ $w }}</option>@endforeach</select>
            <textarea class="inp" name="note" rows="2" maxlength="1000" aria-label="ملاحظتك" placeholder="أين العيب؟ (اختياري للسليمة)"></textarea><button class="btn sm">احفظ المراجعة</button></form></details>@endif
    @endif
    @if ($r['cost'])<p class="tk-hint">كلفة الجولة {{ \App\Support\Ai\Workforce\Money::say($r['cost']['spent']) }}@if ($r['cost']['unknown'])، ومعها {{ \App\Support\Platform\Counted::of($r['cost']['unknown'], 'call') }} بكلفة غير معلومة@endif</p>@endif
    @if ($r['can_decide'] || $r['can_return'] || $r['can_restart'])<footer>
        @if ($r['can_decide'])<form method="POST" action="{{ route('ai.workforce.accept', $r['id']) }}">@csrf<button class="btn p">✓ اقبلها وأكمل المهمة</button></form>@endif
        @if ($r['can_return'])<details><summary class="btn ghost">أعدها بسبب</summary><form method="POST" action="{{ route('ai.workforce.return', $r['id']) }}">@csrf<textarea class="inp" name="why" rows="2" required maxlength="1000" aria-label="ما ينقصها" placeholder="ما ينقصها؟"></textarea>@if ($r['review'] !== null)<select class="inp" name="fault" aria-label="نوع العيب"><option value="">نوع العيب (اختياري)</option>@foreach (\App\Support\Ai\Workforce\Reviews::FAULTS as $k => $w)<option value="{{ $k }}">{{ $w }}</option>@endforeach</select>@endif<button class="btn sm">أعدها إليه</button></form></details>@endif
        @if ($r['can_restart'])<form method="POST" action="{{ route('ai.workforce.again', $r['id']) }}">@csrf<button class="btn">{{ $r['state'] === 'queued' ? 'شغّله الآن' : 'أعد التشغيل' }}</button></form>@endif
    </footer>@endif
</article>
