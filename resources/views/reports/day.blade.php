@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'تفصيل يوم — ' . FieldMask::title('hr', $emp))
@section('content')
@php
    $effTone = $c['tones']['effective'];   // النغمةُ من الكاتب (N-29)
    $hid = $c['hid'];   // ما حُجب من هذا اليوم عن القارئ
    $canFinalize = hub_can(auth()->user(), 'hr', 'e') || auth()->user()->role?->is_owner;
@endphp
<div class="hero">
    <div>
        <h2>👤 {{ FieldMask::title('hr', $emp) }} <span class="sub mono">{{ $date }}</span></h2>
        <div class="sub">ما ثبت، وما كُتب، وما احتُسب.</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn ghost sm" href="{{ route('reports.index', ['date' => $date]) }}">‹ مركز التقارير</a>
    </div>
</div>

<ol class="pe-chain">
    {{-- ورديّةٌ عبرت منتصفَ الليل وما تزال مفتوحة (التحقّقُ الثاني عشر · ع‑٥):
         كانت هذه الصفحةُ وحدَها لا تقرأ `open_shift` فتقول «لم يسجّل» لمن هو على
         رأسِ عملِه — وشاشةُ المدير وبطاقتُه تقولانها. --}}
    @if (! $c['physical'] && ! empty($c['open_shift']))
        <li class="st ok"><b>على رأس العمل</b>
            <span>@if ($c['open_shift']['since']) منذ {{ $c['open_shift']['since'] }} (أمس) @else منذ أمس @endif</span></li>
    @else
        <li class="st"><b>{{ $c['labels']['physical'] }}</b><span>الحضور الفعليّ</span></li>
    @endif
    <li class="st"><b class="mono">@if (isset($hid['in']) && isset($hid['out'])){{ FieldMask::TEXT }}@else{{ isset($hid['in']) ? 'محجوب' : ($c['time_in'] ?: '—') }}@if (isset($hid['out'])) – محجوب @elseif ($c['time_out']) – {{ $c['time_out'] }}@endif @endif</b><span>حضور — انصراف
        {{-- F11: دخولٌ بلا انصرافٍ في يومٍ ماضٍ — شارةٌ صريحةٌ ورابطُ التصحيح --}}
        @if (! isset($hid['out']) && $c['checked_in'] && ! $c['checked_out'] && $date < \App\Support\Platform\BusinessDate::today())
            @if ($c['attendance'] && hub_can(auth()->user(), 'attend', 'e'))
                <a class="bdg wn" href="{{ route('m.edit', ['attend', $c['attendance']->id]) }}" title="صحّح صفَّ الحضور — الساعاتُ لا تُختلق">انصراف مفقود ✎</a>
            @else
                <span class="bdg wn">انصراف مفقود</span>
            @endif
        @endif</span></li>
    <li class="st"><b>{{ $c['labels']['compliance'] }}</b><span>التقرير</span></li>
    @if ($c['verdict_pending'] ?? false)
        <li class="st"><b>—</b><span>الحالة المحتسَبة
            <span class="sub">لم يبدأ الدوامُ بعد</span></span></li>
    @else
        <li class="{{ 'st ' . $effTone }}"><b>{{ $c['labels']['effective'] }}</b><span>الحالة المحتسَبة</span></li>
    @endif
    @if (isset($hid['out']))<li class="st"><b>{{ FieldMask::TEXT }}</b><span>مهلة التقرير</span></li>
    @elseif ($c['deadline_at'])<li class="st"><b class="mono">{{ $c['deadline_at']->format('Y-m-d H:i') }}</b><span>مهلة التقرير</span></li>@endif
</ol>

<div class="pe-why">
    <p>📌 {{ $c['reason'] }}
        @if ($c['finalized'])<br><b>خُتم يدويّاً</b> — {{ $c['finalized_note'] }} <span class="mono">({{ optional($c['finalized_at'])->format('Y-m-d H:i') }})</span>@endif</p>

    @if ($canFinalize && $c['attendance'])
        <form method="post" action="{{ route('reports.finalize', $c['attendance']->id) }}" class="pe-ask">
            @csrf
            <label>ختمُ الأثر (§90)<br>
                <select name="outcome" class="in">
                    <option value="present">حاضر (قبول تقرير متأخر)</option>
                    <option value="excused">معذور</option>
                    <option value="absent_due_to_missing_report">غياب لعدم التقرير</option>
                    <option value="non_compliant">غير ممتثل</option>
                    <option value="clear">رفع الختم (اشتقاق حيّ)</option>
                </select></label>
            <label style="flex:1;min-width:200px">السبب (موثّق)<br><input type="text" name="note" class="in" style="width:100%" placeholder="سبب الختم — يُدقَّق"></label>
            <button class="btn sm">ختم</button>
        </form>
    @endif
</div>

<section class="pe-log">
    @php
        // قيمةُ الحقل، أو `null` ومعها «محجوب»: الفراغُ والمحجوبُ لا يُكتبان سواءً
        $wHid = fn (string $k) => ! $mine && FieldMask::hidden('updates', $k);
        $wGone = array_keys(array_filter(['المشروع' => $wHid('projectId'), 'المهمة' => $wHid('taskId'), 'الإنجاز' => $wHid('done'), 'الجاري' => $wHid('doing'),
            'العوائق' => $wHid('problems'), 'التالي' => $wHid('next'), 'التقدم' => $wHid('progress'), 'الساعات' => $wHid('hours')]));
    @endphp
    <h3>بنود اليوم @unless (isset($hid['report'])) ({{ $entries->count() }}) @endunless</h3>
    @if ($wGone && $entries->isNotEmpty())<div class="sub">{{ FieldMask::TEXT }} في كل بند: {{ implode('، ', $wGone) }}.</div>@endif
    @forelse ($entries as $w)
        @php $rs = $w->review_status ?: 'pending_review'; @endphp
        <article class="{{ $rs === 'accepted' ? 'ok' : ($rs === 'needs_revision' ? 'wn' : '') }}">
            <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap">
                <div>
                    <b>{{ $wHid('projectId') ? 'مشروعٌ محجوب' : ($w->project ? FieldMask::title('projects', $w->project) : 'عمل داخليّ/غير مرتبط بمشروع') }}</b>
                    @if ($w->task)<span class="sub">· مهمّة: {{ FieldMask::title('tasks', $w->task) }}</span>@endif
                    <span class="bdg {{ $rs==='accepted'?'ok':($rs==='needs_revision'?'wn':'') }}">
                        {{ ['pending_review'=>'بانتظار المراجعة','accepted'=>'مقبول','needs_revision'=>'يحتاج تنقيحاً'][$rs] ?? 'بانتظار' }}</span>
                </div>
                <div class="sub mono">{{ optional($w->submitted_at)->format('H:i') }} · {{ $w->hours ? number_format((float)$w->hours,1).' س' : '' }}</div>
            </div>
            <div class="did">✅ {{ $wHid('done') ? FieldMask::TEXT : $w->done }}</div>
            @if ($w->doing)<div class="sub">🔧 جارٍ: {{ $w->doing }}</div>@endif
            @if ($w->problems)
                <div class="sub" style="color:var(--coral-ink)">🚧 عوائق: {{ $w->problems }}</div>
                {{-- **المعوّقُ يصير التزاماً** (v2.558): مالكٌ وموعدٌ وحالةٌ تُغلَق.
                     والزرُّ لمن يكتب البلاغاتِ وحدَه؛ والمُحوَّلُ سلفاً يُعرَض لا يُكرَّر. --}}
                @php $wIssue = data_get($w->meta, 'issue_id'); @endphp
                @if ($wIssue)
                    <div class="sub">🔗 <a href="{{ route('m.show', ['issues', $wIssue]) }}">حُوّل إلى بلاغ — افتحه</a></div>
                @elseif (hub_can(auth()->user(), 'issues', 'a') && ! FieldMask::hidden('updates', \App\Http\Controllers\Web\ReportsController::BLOCKER))
                    <form method="POST" action="{{ route('reports.blocker.issue', $w->id) }}" style="margin-top:4px">
                        @csrf
                        <button class="btn ghost xs" type="submit">🚩 حوّله إلى بلاغ</button>
                    </form>
                @endif
            @endif
            @if ($w->next)<div class="sub">➡️ التالي: {{ $w->next }}</div>@endif
            @if ($w->progress !== null && $w->task)
                <div class="sub">📈 تقدّمٌ مقترح: {{ (float)$w->progress }}٪ @unless (FieldMask::hidden('tasks', 'progress')) (المهمّة الآن {{ (float)($w->task->progress ?? 0) }}٪) @endunless</div>@endif
            @if ($w->review_feedback)<div class="sub" style="border-inline-start:3px solid var(--amber);padding-inline-start:8px;margin-top:4px">💬 ملاحظة المراجع: {{ $w->review_feedback }}</div>@endif

            @if ($canReview[(string) $w->id] ?? false)
                {{-- ═══ المدقّق (§٣.٤ · A3): ملاحظتُه للمراجع وحدَه، ومسودتُه تُعبّأ ولا تُرسَل —
                     الموظّفُ لا يرى إلّا ما حرّره المراجعُ وأرسله بـ«طلب تنقيح» (قرارُ المالك §٣.٦) ═══ --}}
                @php $notes = $auditNotes[(string) $w->id] ?? []; $draftNote = collect($notes)->pluck('note')->filter()->first(); @endphp
                @foreach ($notes as $n)
                    <div class="sub" style="border-inline-start:3px solid var(--violet);padding-inline-start:8px;margin-top:6px" data-auditor-note>
                        🔎 <b>المدقّق · {{ $n['label'] }}</b>@if ($n['ai']) <span class="bdg">بالذكاء — تحقّق</span>@endif — {{ $n['summary'] }}
                    </div>
                @endforeach
                {{-- **المسودةُ اقتراحٌ لا قيمة:** لا تُعبّأ في الحقل — فحقلُ الملاحظة يُرسَل مع «قبول» أيضاً، ومسودةٌ
                     معبّأةٌ كانت ستصل الموظّفَ حين يرفض المراجعُ حكمَ المدقّق ويقبل التقرير. زرٌّ ينسخها إلى الحقل
                     بقرار المراجع، ثمّ يحرّرها ويرسلها بـ«طلب تنقيح». --}}
                @if ($draftNote)
                    <div class="sub" style="margin-top:4px" data-auditor-draft>
                        ✍️ مسودةٌ مقترحة: «<span data-draft-text>{{ $draftNote }}</span>»
                        <button type="button" class="btn ghost xs"
                            data-fill-into="input[name=feedback]" data-fill-from="[data-draft-text]">استعمل المسودة</button>
                    </div>
                @endif
                <form method="post" action="{{ route('reports.review.act', $w->id) }}" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;align-items:center">
                    @csrf
                    <input type="text" name="feedback" class="in" placeholder="ملاحظة (لطلب التنقيح)" style="flex:1;min-width:160px">
                    <button class="btn xs" name="action" value="accept">✅ قبول</button>
                    <button class="btn ghost xs" name="action" value="needs_revision">✏️ طلب تنقيح</button>
                    @if ($rs === 'accepted')<button class="btn ghost xs" name="action" value="reopen">↩️ إعادة فتح</button>@endif
                    <a class="btn ghost xs" href="{{ route('m.show', ['updates', $w->id]) }}">↗</a>
                </form>
            @endif
        </article>
    @empty
        <div class="sub">@if (isset($hid['report']))بنود التقرير {{ FieldMask::TEXT }}.@else لا بنودَ تقريرٍ لهذا اليوم. {{ isset($hid['leave']) ? '' : ($c['report_required'] ? 'التقريرُ مطلوب.' : 'التقريرُ غيرُ مطلوبٍ اليوم.') }}@endif</div>
    @endforelse
</section>
@endsection
