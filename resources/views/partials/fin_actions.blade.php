{{-- «سجّل دفعة» على المستند المالي — يتوقع $row. تظهر لغير المسدَّد ولمن يملك fin.e --}}
@php
    $finRemain = max(0, (float) ($row->total ?? 0) - (float) ($row->paid ?? 0));
    $finDead = in_array((string) $row->state, config('hub.fin.dead'), true);
    $finBanks = hub_can(auth()->user(), 'banks', 'v')
        ? hub_scope(\App\Models\BankAccount::query()->whereNull('deleted_at'), 'banks')->orderBy('name')->limit(50)->pluck('name', 'id')
        : collect();
    $finCur = hub_field_mode(auth()->user(), 'fin', 'currency') === 'hide' ? '(العملة محجوبة)' : ($row->currency ?: setting('app.currency', 'د.ك'));
    // ما حُجب عن القارئ في الحقول لا تقوله البطاقة: المدفوعُ يحجب سجلَّ دفعاته، وأيُّهما حُجب حجب المتبقّي والنسبة
    [$finHideT, $finHideP] = [hub_field_mode(auth()->user(), 'fin', 'total') === 'hide', hub_field_mode(auth()->user(), 'fin', 'paid') === 'hide'];
    $finHide = $finHideT || $finHideP;
    $finPayments = $finHideP ? collect() : collect((array) ((((array) $row->meta)['payments']) ?? []));
@endphp

@php $finTotal = (float) ($row->total ?? 0); $finPaid = (float) ($row->paid ?? 0); $finW = $finTotal > 0 ? min(100, max(0, round($finPaid / $finTotal * 100))) : 0; @endphp
@if (($finPayments->isNotEmpty() && hub_can(auth()->user(), 'fin', 'v')) || (! $finDead && hub_can(auth()->user(), 'fin', 'e') && ($finRemain > 0 || $finPaid > 0)))
<section class="wq-till"><h3>التحصيل</h3>
    @unless ($finHide)<div class="wq-run" role="img" aria-label="سُدِّد {{ $finW }}٪"><i style="--w:{{ $finW }}%"></i></div>
    <p class="wq-ends"><span>سُدِّد <b class="mono">{{ \App\Support\Finance\Currency::format($finPaid, $finCur) }}</b></span><span>المتبقي <b class="mono">{{ \App\Support\Finance\Currency::format($finRemain, $finCur) }} {{ $finCur }}</b> من <span class="mono">{{ \App\Support\Finance\Currency::format($finTotal, $finCur) }}</span></span></p>
    @else @if (! $finHideP)<p class="wq-ends"><span>سُدِّد <b class="mono">{{ \App\Support\Finance\Currency::format($finPaid, $finCur) }}</b> {{ $finCur }}</span></p>@endif @endunless
    {{-- (الجولة 1 · F15) الدفعةُ سجلٌّ محترم: ما سُجّل يُعرَض بتاريخه ومرجعه — والعكسُ بسالبٍ وسببه --}}
    @if ($finPayments->isNotEmpty() && hub_can(auth()->user(), 'fin', 'v'))
    <h4>سجل الدفعات <small>{{ $finPayments->count() }}</small></h4>
    <ol class="wq-slips">@foreach ($finPayments->reverse()->take(15) as $p)
        @php $pAmt = (float) ($p['amount'] ?? 0); @endphp
        <li class="{{ $pAmt < 0 ? 'late' : '' }}"><div><b class="mono">{{ number_format($pAmt, 3) }} {{ $finCur }}</b><small>{{ $pAmt < 0 ? 'عكس، ' : '' }}<bdi class="mono">{{ $p['at'] ?? '—' }}</bdi></small><small>{{ ($p['ref'] ?? '') !== '' ? $p['ref'] : 'بلا مرجع' }}</small>@if (($p['note'] ?? '') !== '' || ($p['reason'] ?? '') !== '')<small>{{ ($p['note'] ?? '') !== '' ? $p['note'] : $p['reason'] }}</small>@endif</div></li>
    @endforeach</ol>
    @endif
@if (! $finDead && $finRemain > 0 && hub_can(auth()->user(), 'fin', 'e'))
    <h4>سجّل دفعة <small>تنقل الحالة آلياً وتحرّك رصيد الحساب المختار</small></h4>
        {{-- (F15) معاينةُ المبلغ المفسَّر قبل الحفظ: «2,50.00» كانت تُفسَّر 250.00 وتُسجَّل بصمت --}}
        <form method="POST" action="{{ route('fin.act', $row->id) }}" hx-boost="false" class="wq-invite"
              data-amount-invalid="المبلغ غير مقروء — اكتبه رقماً عشرياً صريحاً بلا فواصل آلاف (مثل 2500.000)"
              data-amount-confirm="تأكيد الدفعة: سيُسجَّل مبلغ {amount} {{ $finCur }} — هل هذا ما قصدت؟">
            @csrf
            <input type="hidden" name="do" value="pay">
            <label>
                <span class="sub">المبلغ</span>
                <input class="inp mono" type="number" step="any" min="0.001" @unless ($finHide) max="{{ $finRemain }}" value="{{ $finRemain }}" @endunless
                       name="amount" required>
            </label>
            <label>
                <span class="sub">تاريخ الدفعة</span>
                <input class="inp mono" type="date" name="payDate" value="{{ now()->toDateString() }}">
            </label>
            <label>
                <span class="sub">المرجع (رقم حوالة/شيك)</span>
                <input class="inp" name="payRef" maxlength="200" placeholder="اختياري">
            </label>
            <label>
                <span class="sub">ملاحظة</span>
                <input class="inp" name="payNote" maxlength="500" placeholder="اختياري">
            </label>
            {{-- «بلا حساب» قيمةٌ صريحة لا فراغ: الفراغُ عند المحرّك حسابُ المستند. وحسابٌ لا يراه القارئُ (أو حقلُه محجوبٌ عنه) يُسمّى ولا يُكشف. ومن حُجب عنه لا يُعرض عليه «بلا حساب»: يردّها المحرّك --}}
            @php ['own' => $finOwn, 'unlisted' => $finAsDoc, 'hidden' => $finVeil] = \App\Support\Finance\FinPayment::documentBank(auth()->user(), $row, $finBanks->keys()->map(fn ($k) => (string) $k)->all()); @endphp
            @if ($finBanks->isNotEmpty() || $finAsDoc)
                <label>
                    <span class="sub">الحساب البنكي / الصندوق</span>
                    <select class="inp" name="bankId">
                        @if ($finAsDoc)<option value="" selected>— الحساب المسجل على المستند —</option>@endif
                        @unless ($finVeil)<option value="{{ \App\Support\Finance\FinPayment::NO_BANK }}" @selected(! $finAsDoc && $finOwn === null)>— بلا حساب —</option>@endunless
                        @foreach ($finBanks as $bid => $bname)
                            <option value="{{ $bid }}" @selected($finOwn === (string) $bid)>{{ $bname }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <button class="btn p">سجّل الدفعة</button>
        </form>
@endif
{{-- (الجولة 1 · F15) عكسُ دفعة: خطأُ الإدخال لم يعد طريقاً بلا عودة — بسببٍ إلزاميٍّ يُوثَّق --}}
@if (! $finDead && $finPaid > 0 && hub_can(auth()->user(), 'fin', 'e'))
    {{-- دُفع من أكثرَ من حساب؟ يختار الإنسانُ أيُّها يُعكَس، ولا مبلغَ مقترَحاً: المدفوعُ كلُّه ليس من واحدٍ منها --}}
    @php $finMany = count(\App\Support\Finance\FinPayment::bankNets($row)) > 1; $finChoices = $finMany ? \App\Support\Finance\FinPayment::reverseChoices(auth()->user(), $row) : []; @endphp
    <details class="wq-more"><summary>عكس دفعة</summary>
        <p class="wq-nil">يعيد المبلغَ ويشتقّ الحالة من جديد ويحرّك رصيدَ البنك عكسياً ويولّد قيداً معاكساً، والسببُ يُقيَّد في سجل التدقيق.</p>
        <form method="POST" action="{{ route('fin.act', $row->id) }}" hx-boost="false" class="wq-invite"
              data-amount-invalid="مبلغ العكس غير مقروء — اكتبه رقماً عشرياً صريحاً"
              data-amount-confirm="عكس دفعة بمبلغ {amount} {{ $finCur }} — يعيد المبلغَ ويحرّك الرصيدَ عكسياً. متابعة؟">
            @csrf
            <input type="hidden" name="do" value="reverse">
            <label>
                <span class="sub">مبلغ العكس{{ $finHideP ? '' : ' (حتى ' . number_format($finPaid, 3) . ')' }}</span>
                <input class="inp mono" type="number" step="any" min="0.001" @unless ($finHideP) max="{{ $finPaid }}" @unless ($finMany) value="{{ $finPaid }}" @endunless @endunless
                       name="amount" required>
            </label>
            @if ($finMany)
            <label>
                <span class="sub">من أيِّ حساب؟ (دُفع هذا المستند من أكثر من حساب)</span>
                <select class="inp" name="bankId" required>
                    <option value="">— اختر الحساب —</option>
                    @foreach ($finChoices as $cv => $cl)<option value="{{ $cv }}">{{ $cl }}</option>@endforeach
                </select>
                @unless ($finChoices)<small>الحساباتُ التي دُفع منها خارج نطاقك، فاطلب العكس ممّن يملكها.</small>@endunless
            </label>
            @endif
            <label>
                <span class="sub">سبب العكس (إلزامي)</span>
                <input class="inp" name="reason" maxlength="500" required placeholder="مثال: خطأ إدخال — 2,50.00 سُجّلت 250.00">
            </label>
            <button class="btn dn">اعكس الدفعة</button>
        </form></details>
@endif
</section>
@endif
