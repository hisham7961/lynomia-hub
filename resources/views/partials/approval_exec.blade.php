@use('App\Support\Platform\Modules\FieldMask')
{{-- بطاقة تنفيذ العملية المحمية على صفحة الموافقة — يتوقع: $row (Approval) --}}
@php
    $tdef   = $row->mod ? hub_mod($row->mod) : null;
    $target = \App\Support\Platform\Approvals\ApprovalContent::target($row);
    // ما سيتغيّر بحقِّ القارئ حقلاً حقلاً — من الحساب الذي يقرؤه الجوال
    $diff     = \App\Support\Platform\Approvals\ApprovalChanges::for($row, auth()->user(), $target);
    $gone     = \App\Support\Platform\Approvals\ApprovalLife::expired($row);
    $dueAt    = \App\Support\Platform\Approvals\ApprovalLife::deadline($row);
    $apHid = fn (string|array $k) => FieldMask::hidden('approvals', $k);
    $pending  = $apHid('status') ? $row->decided_at === null : $row->isPending();
    $canJudge = \App\Support\Access\CompanyAuthority::approves(auth()->user(), $row) && ! $gone;
    $reqName  = ($by = $row->requester()) ? (\App\Models\User::find($by)?->name ?? '—') : null;
    $digest   = $pending ? \App\Support\Platform\Approvals\ApprovalContent::shown($row, $target) : null;
@endphp
@php
    $apOk   = $apHid('status') || hub_ar_norm((string) $row->status) !== hub_ar_norm('مرفوض');
    $apWho  = fn ($id) => $id ? (\App\Models\User::whereKey($id)->value('name') ?? '—') : null;
    // المتتابعُ (`ApprovalChain`) خطواتُه مكانَ «بانتظار الحسم»؛ وغيرُه يحسمه أيُّ عضوٍ في مساره وحدَه
    $apTurn = \App\Support\Platform\Approvals\ApprovalChain::sheet($row);
    $apChain = $apHid(['chain', 'approverId']) ? null : $apTurn;
    $apNames = collect((array) $row->chain)->map($apWho)->filter();
    $apWait = $apHid(['chain', 'approverId']) ? null
        : ($apChain ? $apChain['turn_name'] : ($apNames->implode('، ') . ($apNames->count() > 1 ? '، يحسمه أيُّهم' : '') ?: $apWho($row->approver_id)));
    $apPath = [
        ['label' => 'قُدّم الطلب', 'state' => 'done', 'sub' => trim(($reqName ?? $apWho($row->created_by) ?? '') . ' · ' . $row->created_at?->format('Y-m-d H:i'), ' ·')],
        ['label' => $pending ? 'بانتظار الحسم' : ($row->closed_as && ! $apHid('status') ? 'لم يُحسم' : 'رُوجع'), 'state' => $pending ? 'now' : 'done',
         'sub' => $pending ? (($apWait ? 'لدى ' . $apWait . ' · ' : '') . 'منذ ' . $row->created_at?->diffForHumans(null, true)) : null],
        ['label' => $pending ? ($row->mod ? 'التنفيذ' : 'القرار') : ($apHid('status') ? 'القرار ' . FieldMask::TEXT : (\App\Support\Platform\Approvals\ApprovalLife::CLOSED[$row->closed_as] ?? (string) $row->status)),
         'state' => $pending || ($row->closed_as && ! $apHid('status')) ? 'todo' : ($apOk ? 'done' : 'bad'),
         'sub' => $row->decided_at ? trim(($apWho($row->decided_by) ?? '') . ' · ' . $row->decided_at->format('Y-m-d H:i'), ' ·') : null],
    ];
    if ($apChain) {
        array_splice($apPath, 1, 1, array_map(fn ($s) => ['label' => $s['name'],
            'state' => ['done' => 'done', 'now' => 'now', 'refused' => 'bad'][$s['state']] ?? 'todo',
            'sub' => match ($s['state']) {
                'done' => ($s['by'] ? 'وافق عنه ' . $s['by'] : 'وافق') . ($s['at'] ? ' · ' . \Illuminate\Support\Carbon::parse($s['at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i') : ''),
                'now' => $s['able'] ? 'الدورُ عنده الآن' : 'الدورُ عنده ولا يستطيع الحسمَ الآن، فيأخذ خطوتَه مالكُ النظام',
                'refused' => $s['by'] ? 'رفض عنه ' . $s['by'] : 'رفض',
                'closed' => 'لم يُحسم',
                default => 'لم يصل إليه الدور' . ($s['able'] ? '' : '، ولا يستطيع الحسمَ الآن'),
            }], $apChain['steps']));
    }
@endphp
@php
    // السابق والتالي بين ما ينتظر الحسم — بنطاق القارئ نفسِه
    $apQ = $pending && ! $apHid('status') ? hub_read('approvals', auth()->user())->whereNull('decided_at') : null;
    $apIds = $apQ ? $apQ->where('status', 'معلّق')->orderBy('created_at')->orderBy('id')->limit(200)->pluck('id')->all() : [];
    $apAt = array_search($row->id, $apIds, true);
@endphp
@if ($apAt !== false && count($apIds) > 1)
    <nav class="apnav" aria-label="بقية الطلبات">
        <span>{{ $apAt + 1 }} من {{ count($apIds) }} بانتظار الحسم</span>
        @if ($apAt > 0)<a class="btn sm" href="{{ route('m.show', ['approvals', $apIds[$apAt - 1]]) }}">السابق</a>@endif
        @if ($apAt < count($apIds) - 1)<a class="btn sm" href="{{ route('m.show', ['approvals', $apIds[$apAt + 1]]) }}">التالي</a>@endif
    </nav>
@endif
@if ($row->mod)
<div class="card appaper">
    @include('partials.approval_stamp')
    <h3>{{ $pending ? '⚡ عملية محمية بانتظار الحسم' : '⚡ عملية محمية' }}</h3>
    @include('lds.path', ['steps' => $apPath])
    <div class="crow" style="margin-bottom:10px">
        <span class="chip">{{ $row->op === 'd' ? '🗑 حذف' : '✏️ تعديل' }} في {{ $tdef['label'] ?? $row->mod }}</span>
        @if ($target)<a class="chip" href="{{ route('m.show', [$row->mod, $row->record_id]) }}">فتح السجل الهدف ←</a>@endif
        @if ($reqName)<span class="chip">طلبها: {{ $reqName }}</span>@endif
        @if ($row->decided_at)<span class="chip">حُسمت {{ $row->decided_at->diffForHumans() }}</span>@endif
        @if ($pending && $dueAt)<span class="chip">{{ $gone ? 'انتهت مهلتُه' : 'تنتهي مهلتُه' }} {{ $dueAt->format('Y-m-d') }}</span>@endif
    </div>

    @if ($diff['rows'])
        <div class="tblwrap"><table class="tbl">
            <thead><tr><th>الحقل</th><th>القيمة الحالية</th><th>القيمة المطلوبة</th></tr></thead>
            <tbody>
                @foreach ($diff['rows'] as $d)
                    <tr><td><div><b>{{ $d['label'] }}</b>@if ($pending && ! $d['applies'])<div class="sub">{{ $d['why'] }}</div>@endif</div></td>
                        <td class="sub">{{ \Illuminate\Support\Str::limit($d['current'], 60) }}</td>
                        <td>{{ \Illuminate\Support\Str::limit($d['requested'], 60) }}</td></tr>
                    @include('partials._approval_whole', ['label' => $d['label'], 'cur' => $d['current'], 'new' => $d['requested'], 'open' => $pending && $canJudge])
                @endforeach
            </tbody>
        </table></div>
        @if ($pending && $canJudge && ! $diff['hidden'] && ! in_array(true, array_column($diff['rows'], 'applies'), true))
            <p class="sub"><b>لن يُكتب شيءٌ من هذا الطلب باعتمادك.</b> اتركه لمعتمِدٍ يملك كتابتَه.</p>
        @endif
    @elseif ($row->op === 'e' && $target && ! $diff['hidden'])
        <div class="sub">لا فروقات عن القيم الحالية</div>
    @elseif ($row->op === 'd' && $target)
        <div class="sub">سيُنقل السجل «{{ \Illuminate\Support\Str::limit(FieldMask::title($row->mod, $target) ?: $row->record_id, 50) }}» إلى السلة عند الاعتماد</div>
    @elseif (! $target)
        <div class="sub txt-bad">السجل الهدف لم يعد موجوداً</div>
    @endif
    @if ($diff['hidden'])
        <p class="sub"><b>في الطلب {{ \App\Support\Platform\Counted::of($diff['hidden'], 'field') }} خارجَ ما تراه.</b>@if ($pending && $canJudge) لا يُكتب باعتمادك ما لا تملك كتابتَه.@endif</p>
    @endif

    <div class="apsign">
        <div><b>{{ $reqName ?? $apWho($row->created_by) ?? 'غير مسجَّل' }}</b><span>قدّم الطلب</span></div>
        <div class="{{ $row->decided_at ? '' : 'nil' }}"><b>{{ $row->decided_at ? ($apWho($row->decided_by) ?? '—') : ($apWait ?: 'المعتمِد') }}</b><span>{{ $row->decided_at ? 'حسمه ' . $row->decided_at->format('Y-m-d') : ($pending ? 'لم يوقّع بعد' : 'حُسم بلا توقيعٍ مسجَّل') }}</span></div>
    </div>
    @if (filled($row->decision_note) && ! $apHid('status'))<p class="sub"><b>سبب القرار:</b> {{ $row->decision_note }}</p>@endif
    {{-- ما تُكتب حالُه من صفحته يُحسم منها: من هنا لا يُقرأ ما فيه --}}
    @php $apPage = \App\Support\Platform\Modules\RecordDesk::pageOf($row); $canJudge = $canJudge && $apPage === null; @endphp
    @if ($pending && $apPage && $target)<p class="sub">يُحسم من صفحة السجلِّ نفسِه بعد قراءته. <a href="{{ $apPage }}">افتحها</a></p>@endif
    @if ($pending && $canJudge && $target)
        @include('partials._approval_decide', ['row' => $row, 'verb' => '✓ اعتماد وتنفيذ', 'digest' => $digest, 'chain' => $apTurn,
                                               'confirm' => 'اعتماد العملية وتنفيذها الآن؟'])
    @endif
    @include('partials._approval_life')
</div>
@else
{{--
    **طلبُ العمل** (شراءٌ · مصروفٌ · إجازة) — لا `mod` له ولا سجلَّ خلفه.

    كانت البطاقةُ كلُّها ملفوفةً بـ`@if ($row->mod)`، فبُنيت للعمليّةِ المحميّةِ
    وحدَها. والنتيجةُ أنّ مديراً يقرأ في صباحه «عمليات موقوفة لن تُنفَّذ قبل
    اعتمادك» يفتح البندَ فلا يجد زرّاً — والنماذجُ الوحيدةُ في الصفحة: خروجٌ
    وتعليقٌ وإرفاق. (المراجعةُ الشاملة · الطبقة ٢ · L2-01)

    والقرارُ هنا **قرارٌ لا تنفيذ**: لا سجلَّ يُعدَّل، وإنّما يُختَم القرارُ
    ويَبلغ صاحبَه فيرتفع الحجزُ عن العمل.
--}}
<div class="card appaper">
    @include('partials.approval_stamp')
    <h3>{{ $pending ? '✋ طلبُ عملٍ بانتظار الحسم' : '✋ طلبُ عمل' }}</h3>
    @if ($apHid(['amount', 'currency']))<p class="sub">المبلغ {{ FieldMask::TEXT }}: اسأل من يراه قبل أن تحسم.</p>
    @elseif ($row->amount !== null)<div class="apsum">{{ \App\Support\Finance\Currency::format($row->amount, $row->currency) }} <small>{{ $row->currency ?: setting('app.currency', 'د.ك') }}</small></div>@endif
    @include('lds.path', ['steps' => $apPath])
    <div class="crow" style="margin-bottom:10px">
        @if ($row->type && ! $apHid('type'))<span class="chip">{{ $row->type }}</span>@endif
        @if ($row->amount !== null && ! $apHid(['amount', 'currency']))
            <span class="chip">{{ \App\Support\Finance\Currency::format($row->amount, $row->currency) }}
                {{ $row->currency ?: setting('app.currency', 'د.ك') }}</span>
        @endif
        @if ($reqName)<span class="chip">طلبها: {{ $reqName }}</span>@endif
        @if ($row->due && ! $apHid('due'))<span class="chip">الاستحقاق: {{ $row->due->format('Y-m-d') }}</span>@endif
        @if ($row->decided_at)<span class="chip">حُسمت {{ $row->decided_at->diffForHumans() }}</span>@endif
        @if ($pending && $dueAt)<span class="chip">{{ $gone ? 'انتهت مهلتُه' : 'تنتهي مهلتُه' }} {{ $dueAt->format('Y-m-d') }}</span>@endif
    </div>
    @if ($apHid('reason'))<div class="sub" style="margin-bottom:10px">سبب الطلب {{ FieldMask::TEXT }}</div>
    @elseif ($row->reason)<div class="sub" style="margin-bottom:10px">{{ $row->reason }}</div>@endif

    <div class="apsign">
        <div><b>{{ $reqName ?? $apWho($row->created_by) ?? 'غير مسجَّل' }}</b><span>قدّم الطلب</span></div>
        <div class="{{ $row->decided_at ? '' : 'nil' }}"><b>{{ $row->decided_at ? ($apWho($row->decided_by) ?? '—') : ($apWait ?: 'المعتمِد') }}</b><span>{{ $row->decided_at ? 'حسمه ' . $row->decided_at->format('Y-m-d') : ($pending ? 'لم يوقّع بعد' : 'حُسم بلا توقيعٍ مسجَّل') }}</span></div>
    </div>
    @if (filled($row->decision_note) && ! $apHid('status'))<p class="sub"><b>سبب القرار:</b> {{ $row->decision_note }}</p>@endif
    @if ($pending && $canJudge)
        @include('partials._approval_decide', ['row' => $row, 'verb' => '✓ اعتماد', 'digest' => $digest, 'chain' => $apTurn,
                                               'confirm' => 'اعتماد هذا الطلب؟'])
    @elseif ($pending && ! $gone)
        <div class="sub">ينتظر قرارَ معتمِدٍ — ولستَ منهم.</div>
    @endif
    @include('partials._approval_life')
</div>
@endif
