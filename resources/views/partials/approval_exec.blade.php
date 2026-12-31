@use('App\Support\Platform\Modules\FieldMask')
{{-- بطاقة تنفيذ العملية المحمية على صفحة الموافقة — يتوقع: $row (Approval) --}}
@php
    $tdef   = $row->mod ? hub_mod($row->mod) : null;
    $target = null; $diff = [];
    if ($tdef && $row->record_id) {
        $tc = '\\App\\Models\\' . $tdef['model'];
        $target = class_exists($tc) ? $tc::withTrashed()->find($row->record_id) : null;
        if ($target && $row->op === 'e') {
            $held = \App\Support\Platform\Approvals\HeldSecrets::open((string) $row->mod, (array) $row->payload);
            foreach ($tdef['fields'] as $f) {
                if (! array_key_exists($f['key'], (array) $row->payload)) continue;
                // المحجوبُ يُسمَّى ولا تُطبع قيمتاه: المعتمِدُ يعرف أنّ في الطلب ما لا يراه
                if (FieldMask::hidden($row->mod, $f['key'])) { $diff[] = ['label' => $f['label'], 'cur' => FieldMask::TEXT, 'new' => FieldMask::TEXT]; continue; }
                $new = $row->payload[$f['key']];
                $cur = $target->{$f['col']} ?? null;
                if (is_array($cur)) $cur = implode('، ', $cur);
                if (is_array($new)) $new = implode('، ', $new);
                if (($f['type'] ?? '') === 'sec') {
                    if ($held !== null && (string) $cur === (string) $held[$f['key']]) continue;
                    [$cur, $new] = [$cur ? '••••' : '—', 'قيمة جديدة'];
                }
                if ((string) $cur === (string) $new) continue;
                $diff[] = ['label' => $f['label'], 'cur' => $cur, 'new' => $new];
            }
        }
    }
    $apHid = fn (string|array $k) => FieldMask::hidden('approvals', $k);
    $pending  = $apHid('status') ? $row->decided_at === null : in_array($row->status, [null, '', 'معلّق'], true);
    $canJudge = hub_approver();
    $reqName  = ($by = $row->requester()) ? (\App\Models\User::find($by)?->name ?? '—') : null;
@endphp
@php
    $apOk   = $apHid('status') || hub_ar_norm((string) $row->status) !== hub_ar_norm('مرفوض');
    $apWho  = fn ($id) => $id ? (\App\Models\User::whereKey($id)->value('name') ?? '—') : null;
    $apWait = $apHid(['chain', 'approverId']) ? null : (collect((array) $row->chain)->map($apWho)->filter()->implode('، ') ?: $apWho($row->approver_id));
    $apPath = [
        ['label' => 'قُدّم الطلب', 'state' => 'done', 'sub' => trim(($reqName ?? $apWho($row->created_by) ?? '') . ' · ' . $row->created_at?->format('Y-m-d H:i'), ' ·')],
        ['label' => $pending ? 'بانتظار الحسم' : 'رُوجع', 'state' => $pending ? 'now' : 'done',
         'sub' => $pending ? (($apWait ? 'لدى ' . $apWait . ' · ' : '') . 'منذ ' . $row->created_at?->diffForHumans(null, true)) : null],
        ['label' => $pending ? ($row->mod ? 'التنفيذ' : 'القرار') : ($apHid('status') ? 'القرار ' . FieldMask::TEXT : (string) $row->status), 'state' => $pending ? 'todo' : ($apOk ? 'done' : 'bad'),
         'sub' => $row->decided_at ? trim(($apWho($row->decided_by) ?? '') . ' · ' . $row->decided_at->format('Y-m-d H:i'), ' ·') : null],
    ];
@endphp
@php
    // السابق والتالي بين ما ينتظر الحسم — بنطاق القارئ نفسِه
    $apQ = $pending && ! $apHid('status') ? hub_read('approvals', auth()->user()) : null;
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
    </div>

    @if ($row->op === 'e' && $diff)
        <div class="tblwrap"><table class="tbl">
            <thead><tr><th>الحقل</th><th>القيمة الحالية</th><th>القيمة المطلوبة</th></tr></thead>
            <tbody>
                @foreach ($diff as $d)
                    <tr><td><b>{{ $d['label'] }}</b></td>
                        <td class="sub">{{ \Illuminate\Support\Str::limit((string) ($d['cur'] ?? '—'), 60) ?: '—' }}</td>
                        <td>{{ \Illuminate\Support\Str::limit((string) $d['new'], 60) }}</td></tr>
                    @include('partials._approval_whole', ['label' => $d['label'], 'cur' => (string) $d['cur'], 'new' => (string) $d['new'], 'open' => $pending && $canJudge])
                @endforeach
            </tbody>
        </table></div>
    @elseif ($row->op === 'e')
        <div class="sub">لا فروقات عن القيم الحالية</div>
    @elseif ($row->op === 'd' && $target)
        <div class="sub">سيُنقل السجل «{{ \Illuminate\Support\Str::limit(FieldMask::title($row->mod, $target) ?: $row->record_id, 50) }}» إلى السلة عند الاعتماد</div>
    @elseif (! $target)
        <div class="sub txt-bad">السجل الهدف لم يعد موجوداً</div>
    @endif

    <div class="apsign">
        <div><b>{{ $reqName ?? $apWho($row->created_by) ?? 'غير مسجَّل' }}</b><span>قدّم الطلب</span></div>
        <div class="{{ $row->decided_at ? '' : 'nil' }}"><b>{{ $row->decided_at ? ($apWho($row->decided_by) ?? '—') : ($apWait ?: 'المعتمِد') }}</b><span>{{ $row->decided_at ? 'حسمه ' . $row->decided_at->format('Y-m-d') : ($pending ? 'لم يوقّع بعد' : 'حُسم بلا توقيعٍ مسجَّل') }}</span></div>
    </div>
    @if ($pending && $canJudge && $target)
        @include('partials._approval_decide', ['row' => $row, 'verb' => '✓ اعتماد وتنفيذ',
                                               'confirm' => 'اعتماد العملية وتنفيذها الآن؟'])
    @endif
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
    @elseif ($row->amount !== null)<div class="apsum">{{ number_format((float) $row->amount, 2) }} <small>{{ $row->currency ?: setting('app.currency', 'د.ك') }}</small></div>@endif
    @include('lds.path', ['steps' => $apPath])
    <div class="crow" style="margin-bottom:10px">
        @if ($row->type && ! $apHid('type'))<span class="chip">{{ $row->type }}</span>@endif
        @if ($row->amount !== null && ! $apHid(['amount', 'currency']))
            <span class="chip">{{ number_format((float) $row->amount, 2) }}
                {{ $row->currency ?: setting('app.currency', 'د.ك') }}</span>
        @endif
        @if ($reqName)<span class="chip">طلبها: {{ $reqName }}</span>@endif
        @if ($row->due && ! $apHid('due'))<span class="chip">الاستحقاق: {{ $row->due->format('Y-m-d') }}</span>@endif
        @if ($row->decided_at)<span class="chip">حُسمت {{ $row->decided_at->diffForHumans() }}</span>@endif
    </div>
    @if ($apHid('reason'))<div class="sub" style="margin-bottom:10px">سبب الطلب {{ FieldMask::TEXT }}</div>
    @elseif ($row->reason)<div class="sub" style="margin-bottom:10px">{{ $row->reason }}</div>@endif

    <div class="apsign">
        <div><b>{{ $reqName ?? $apWho($row->created_by) ?? 'غير مسجَّل' }}</b><span>قدّم الطلب</span></div>
        <div class="{{ $row->decided_at ? '' : 'nil' }}"><b>{{ $row->decided_at ? ($apWho($row->decided_by) ?? '—') : ($apWait ?: 'المعتمِد') }}</b><span>{{ $row->decided_at ? 'حسمه ' . $row->decided_at->format('Y-m-d') : ($pending ? 'لم يوقّع بعد' : 'حُسم بلا توقيعٍ مسجَّل') }}</span></div>
    </div>
    @if ($pending && $canJudge)
        @include('partials._approval_decide', ['row' => $row, 'verb' => '✓ اعتماد',
                                               'confirm' => 'اعتماد هذا الطلب؟'])
    @elseif ($pending)
        <div class="sub">ينتظر قرارَ معتمِدٍ — ولستَ منهم.</div>
    @endif
</div>
@endif
