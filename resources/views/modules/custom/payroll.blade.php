@use('App\Support\Platform\Modules\FieldMask')
{{-- بنود المسيّر وإجراءاته — يتوقع $row (المسيّر) --}}
@php
    $plLines = \App\Models\PayrollLine::where('run_id', $row->id)->orderBy('id')->get();
    // **منطَّقة**: كانت تقرأ أسماءَ الموظفين خاماً، فقارئٌ معزولٌ بشركةٍ يرى
    // أسماءَ موظفي شركةٍ أخرى في بنود المسيّر (v2.321)
    $plNames = hub_scope(\App\Models\Employee::query(), 'hr')
        ->whereIn('id', $plLines->pluck('emp_id'))->pluck('name', 'id');
    // الحالةُ المحجوبة لا تُقرأ من أزرارها: لا أفعالَ على مسيّرٍ لا يعرف القارئُ مرحلتَه
    $plNoSt = FieldMask::hidden('payroll', 'status'); $plNoSum = FieldMask::hidden('payroll', ['total', 'currency']);
    \App\Support\Access\RecordReads::saw('hr', $plNames->keys(), 'payroll', $plNoSum ? ['name'] : ['name', 'salary', 'allow'], ownGate: true);   // راتبُ كلٍّ منهم في بنده
    $plDraft = ! $plNoSt && ($row->status === 'مسودة' || blank($row->status));
    $plCanE = ! $plNoSt && hub_can(auth()->user(), 'payroll', 'e');
    $plNet = fn ($v) => $plNoSum ? FieldMask::TEXT : \App\Support\Finance\Currency::format($v, $row->currency ?: setting('app.currency', 'د.ك'));
    $plCur = $row->currency ?: setting('app.currency', 'د.ك');
@endphp
@php $plAt = ['مسودة' => 0, 'معتمد' => 1, 'مدفوع' => 2][$row->status ?: 'مسودة'] ?? 0; $plTop = max(1, (float) $plLines->max('net')); @endphp
<section class="pe-pay">
    <header><div><span>صافي المسيّر، {{ $plLines->count() }} موظفاً</span><b>{{ $plNet($plLines->sum('net')) }} @unless ($plNoSum)<small>{{ $plCur }}</small>@endunless</b></div>
        <ol>@if ($plNoSt)<li>المرحلة {{ FieldMask::TEXT }}</li>@else @foreach (['مسودة', 'معتمد', 'مدفوع'] as $i => $st)<li class="{{ $i < $plAt ? 'done' : ($i === $plAt ? 'now' : '') }}">{{ $st }}</li>@endforeach @endif</ol></header>
    <h3 class="cardtitle">🧾 بنود المسيّر
        @unless ($plDraft || $plNoSt)<span class="bdg {{ $row->status === 'مدفوع' ? 'ok' : 'wn' }}">{{ $row->status }} 🔏</span>@endunless
    </h3>
    @php $plEdit = $plDraft && $plCanE; @endphp
    @if ($plLines->isNotEmpty())
        {{-- في المسودة: خانات إضافي/خصم/سلف قابلة للإدخال — الصافي يُعاد حسابه عند الحفظ --}}
        @if ($plEdit)<form method="POST" action="{{ route('payroll.act', $row->id) }}">@csrf<input type="hidden" name="do" value="adjust">@endif
        <div class="tblwrap"><table class="tbl">
            <thead><tr><th>الموظف</th><th>الأساسي</th><th>البدلات</th><th>إضافي</th><th>خصومات</th><th>سلف</th><th>الصافي</th></tr></thead>
            <tbody>
            @foreach ($plLines as $l)
                <tr>
                    <td>{{ $plNames[$l->emp_id] ?? '؟' }}</td>
                    <td class="mono">{{ $plNet($l->base) }}</td>
                    <td class="mono">{{ $plNet($l->allow) }}</td>
                    @if ($plEdit)
                        <td><input class="inp mono" type="number" step="any" min="0" style="width:90px"
                            name="ot[{{ $l->id }}]" value="{{ (float) $l->overtime ?: '' }}" placeholder="0"></td>
                        <td><input class="inp mono" type="number" step="any" min="0" style="width:90px"
                            name="de[{{ $l->id }}]" value="{{ (float) $l->deduct ?: '' }}" placeholder="0"></td>
                        <td><input class="inp mono" type="number" step="any" min="0" style="width:90px"
                            name="ad[{{ $l->id }}]" value="{{ (float) $l->advance ?: '' }}" placeholder="0"></td>
                    @else
                        <td class="mono">{{ $l->overtime ? \App\Support\Finance\Currency::format($l->overtime, $plCur) : '—' }}</td>
                        <td class="mono">{{ $l->deduct ? \App\Support\Finance\Currency::format($l->deduct, $plCur) : '—' }}</td>
                        <td class="mono">{{ $l->advance ? \App\Support\Finance\Currency::format($l->advance, $plCur) : '—' }}</td>
                    @endif
                    <td class="mono"><b>{{ $plNet($l->net) }}</b>@unless ($plNoSum)<i class="nt" style="--v:{{ round(max(0, $l->net) / $plTop * 100) }}%" aria-hidden="true"></i>@endunless</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr><th>الإجمالي ({{ $plLines->count() }} موظفاً)</th><th colspan="5"></th>
                <th class="mono">{{ $plNet($plLines->sum('net')) }} @unless ($plNoSum){{ $plCur }}@endunless</th></tr></tfoot>
        </table></div>
        @if ($plEdit)<button class="btn ghost sm" style="margin-top:8px">💾 حفظ التعديلات وإعادة حساب الصافي</button></form>@endif
    @else
        <div class="sub" style="margin-bottom:8px">لا بنود بعد — «توليد المسيّر» يبني سطراً لكل موظفٍ نشط من راتبه وبدلاته.</div>
    @endif

    @if ($plCanE)
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
            @if ($plDraft)
                <form method="POST" action="{{ route('payroll.act', $row->id) }}" class="inline">
                    @csrf<input type="hidden" name="do" value="generate">
                    <button class="btn">⚙️ {{ $plLines->isEmpty() ? 'توليد المسيّر' : 'إعادة التوليد' }}</button>
                </form>
                {{-- زرُّ الاعتمادِ لحاملِ صلاحيةِ اعتمادِ الرواتبِ (أو الرايةِ الجامعة) لا لكلِّ محرِّر --}}
                @if ($plLines->isNotEmpty() && (hub_can(auth()->user(), 'payroll', 'approve') || hub_approver()) && ($plNo = \App\Support\Platform\TwoPeople::whyNot(auth()->user(), $row)))
                    <span class="sub">{{ $plNo }}</span>
                @elseif ($plLines->isNotEmpty() && (hub_can(auth()->user(), 'payroll', 'approve') || hub_approver()))
                    <form method="POST" action="{{ route('payroll.act', $row->id) }}" class="inline">
                        @csrf<input type="hidden" name="do" value="approve">
                        <button class="btn ghost">✅ اعتماد</button>
                    </form>
                @endif
            @elseif ($row->status === 'معتمد')
                <form method="POST" action="{{ route('payroll.act', $row->id) }}" class="inline">
                    @csrf<input type="hidden" name="do" value="pay">
                    <button class="btn">💸 سُجّل الصرف</button>
                </form>
            @endif
        </div>
    @endif
</section>
