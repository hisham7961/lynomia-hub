@use('App\Support\Platform\Modules\FieldMask')
{{-- سطور القيد المزدوج — يتوقع $row (القيد). الإضافة والحذف على المسودة فقط --}}
@php
    // ترتيبٌ حتميّ: created_at بدقّة الثانية يتساوى لسطرين أُضيفا معاً فتختلف
    // القرعةُ بين المحرّكين — الفاصلُ على id التزايديّ يحسمها
    $jlLines = \App\Models\JournalLine::where('entry_id', $row->id)
        ->orderBy('created_at')->orderBy('id')->get();
    // **منطَّقة**: كانت تسكب دليلَ حساباتِ كلِّ الشركات في القائمة — تسريبُ
    // أسماء، وبابُ ربطٍ بحسابِ شركةٍ أجنبية (v2.314)
    $jlAccounts = hub_scope(\App\Models\LedgerAccount::query(), 'accounts2')
        ->whereNull('deleted_at')->orderBy(FieldMask::hidden('accounts2', 'code') ? 'name' : 'code')->orderBy('id')->get(['id', 'code', 'name']);
    $jlAcc = fn ($a) => $a ? implode(' — ', array_filter([FieldMask::hidden('accounts2', 'code') ? null : $a->code, FieldMask::title('accounts2', $a)])) : '؟';
    $jlNames = $jlAccounts->keyBy('id');
    $jlDebit = (float) $jlLines->sum('debit');
    $jlCredit = (float) $jlLines->sum('credit');
    $jlBalanced = $jlDebit > 0 && round($jlDebit, 3) === round($jlCredit, 3);
    // والحالةُ المحجوبة لا تُستنتج من أزرارها: لا تحريرَ لقيدٍ لا يعرف القارئُ أمُرحَّلٌ هو
    $jlNoSt = FieldMask::hidden('entries', 'state');
    $jlPosted = $row->state === 'مرحّل';
    $jlCanE = ! $jlNoSt && hub_can(auth()->user(), 'entries', 'e');
@endphp
<section class="wq-t"><h3>سطور القيد @if ($jlNoSt)<small>حالة القيد {{ FieldMask::TEXT }}، فلا تحرير هنا</small>@elseif ($jlPosted)<span class="bdg ok">مُرحَّل ومقفل</span>@endif</h3>
    @if ($jlLines->isNotEmpty())
    <div class="wq-tee">
        <div><h4>مدين</h4><ul>@forelse ($jlLines->filter(fn ($l) => $l->debit > 0) as $l)<li><span>{{ $jlAcc($jlNames[$l->acc_id] ?? null) }}@if ($l->memo)<small>{{ $l->memo }}</small>@endif</span><b class="mono">{{ number_format($l->debit, 3) }}</b>@if (! $jlPosted && $jlCanE)<form method="POST" action="{{ route('entries.line.drop', [$row->id, $l->id]) }}">@csrf @method('DELETE')<button class="btn ghost xs" aria-label="حذف السطر">حذف</button></form>@endif</li>@empty<li class="z">—</li>@endforelse</ul></div>
        <div><h4>دائن</h4><ul>@forelse ($jlLines->filter(fn ($l) => $l->credit > 0) as $l)<li><span>{{ $jlAcc($jlNames[$l->acc_id] ?? null) }}@if ($l->memo)<small>{{ $l->memo }}</small>@endif</span><b class="mono">{{ number_format($l->credit, 3) }}</b>@if (! $jlPosted && $jlCanE)<form method="POST" action="{{ route('entries.line.drop', [$row->id, $l->id]) }}">@csrf @method('DELETE')<button class="btn ghost xs" aria-label="حذف السطر">حذف</button></form>@endif</li>@empty<li class="z">—</li>@endforelse</ul></div>
    </div>
    <div class="wq-level {{ $jlBalanced ? 'ok' : 'late' }}"><b class="mono">{{ number_format($jlDebit, 3) }}</b><span>{{ $jlBalanced ? 'موزون ✓' : 'غير موزون' }}</span><b class="mono">{{ number_format($jlCredit, 3) }}</b></div>
    @else<p class="wq-nil">لا سطور بعد — القيد رأسٌ بلا جسم حتى تضيف مدينه ودائنه.</p>@endif
    @if (! $jlPosted && $jlCanE)
        <form method="POST" action="{{ route('entries.line', $row->id) }}" class="wq-invite">
            @csrf
            <label><span class="sub">الحساب</span>
                <select class="inp" name="accId" required>
                    <option value="">— اختر —</option>
                    @foreach ($jlAccounts as $a)<option value="{{ $a->id }}">{{ $jlAcc($a) }}</option>@endforeach
                </select></label>
            <label><span class="sub">مدين</span><input class="inp mono" type="number" step="any" min="0" name="debit"></label>
            <label><span class="sub">دائن</span><input class="inp mono" type="number" step="any" min="0" name="credit"></label>
            <label><span class="sub">البيان</span><input class="inp" name="memo"></label>
            <button class="btn ghost sm">＋ سطر</button>
        </form>
        <form method="POST" action="{{ route('entries.post', $row->id) }}" class="wq-do">
            @csrf
            <button class="btn" @disabled(! $jlBalanced)>رحّل القيد</button>
            @unless ($jlBalanced)<span class="sub">الترحيل يتطلب توازن المدين والدائن فوق الصفر.</span>@endunless
        </form>
    @endif
</section>
