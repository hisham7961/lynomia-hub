{{-- تفويضُ المالك. المتغيّرات: $m (Mandates::show) و$d --}}
<section class="ai-form" aria-labelledby="ws-hm"><h3 id="ws-hm">تفويض المالك</h3>
    @if ($m['why_not'])<p class="wf-warn">⚠️ {{ $m['why_not'] }}</p>
    @else<p>{{ $m['goal'] }}</p><p class="tk-hint">كتبه {{ $m['by'] ?? 'المالك' }}، ويسري حتى <span class="mono ltr">{{ $m['until'] }}</span>. الجولات: <span class="mono">{{ $m['used'] }}</span> من <span class="mono">{{ $m['rounds'] }}</span>.</p>@endif
    @if ($m['can_write'])
    <details class="wf-do" @if (old('goal')) open @endif><summary class="btn {{ $m['why_not'] ? 'p' : 'ghost' }}">{{ $m['why_not'] ? 'اكتب تفويضاً' : 'اكتب غيره' }}</summary>
        <form method="POST" action="{{ route('ai.workforce.mandate', $d->id) }}">@csrf<input type="hidden" name="version" value="{{ $d->version_id }}">
            <label>فيمَ تفوّضه؟<textarea class="inp" name="goal" rows="3" required maxlength="1000">{{ old('goal') }}</textarea><small>كل ما يكتبه يبقى مقترحاً ينتظر إنساناً</small></label>
            <div class="row"><label>حتى يوم<input class="inp" type="date" name="until" required min="{{ \App\Support\Platform\BusinessDate::today() }}" max="{{ \App\Support\Platform\BusinessDate::now()->addDays(\App\Support\Ai\Workforce\Mandates::MAX_DAYS)->toDateString() }}" value="{{ old('until') }}"></label>
                <label>أكثر عدد من الجولات<input class="inp ltr" type="number" name="rounds" required min="1" max="{{ \App\Support\Ai\Workforce\Mandates::MAX_ROUNDS }}" value="{{ old('rounds') }}"></label></div>
            <button class="btn p">فوّضه</button></form></details>
    @if (! $m['why_not'])<details class="wf-do"><summary class="btn ghost danger">اسحب التفويض</summary><form method="POST" action="{{ route('ai.workforce.mandate.withdraw', $d->id) }}">@csrf<input class="inp" name="why" required maxlength="300" aria-label="سبب السحب" placeholder="لماذا؟"><button class="btn danger">اسحبه الآن</button></form></details>@endif
    @endif
</section>
