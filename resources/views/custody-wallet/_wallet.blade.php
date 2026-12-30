{{-- كشفُ عهدةِ موظفٍ (مشترَكٌ بين مركز العهدة وتبويب الموظف 360) — يتوقّع:
     $emp (الموظف)، $moves (حركاته)، $balance (الرصيد المشتقّ)، $cur (العملة).
     المبلغُ يحترم `custody.amount` وIBAN يحترم `hr.iban` — لا كشفَ خارج field-mode. --}}
@php
    $amtMode  = hub_field_mode(auth()->user(), 'custody', 'amount');
    $ibanMode = hub_field_mode(auth()->user(), 'hr', 'iban');
    $canReverse = hub_can(auth()->user(), 'custody', 'approve');
    $money = fn ($v) => $amtMode === 'hide' ? '••• محجوب' : number_format((float) $v, 3, '.', '');
    $kinds = [
        'advance' => 'سلفة', 'charge' => 'شحن من بنك', 'expense' => 'مصروف', 'repayment' => 'سداد',
        'transfer_in' => 'تحويل وارد', 'transfer_out' => 'تحويل صادر', 'deduction' => 'خصم راتب',
        'settlement' => 'تسوية', 'correction' => 'تصحيح', 'reversal' => 'عكس',
    ];
@endphp
<section class="wq-book">
    <div class="wq-wal"><small>رصيدُ العهدة</small><strong class="mono">{{ $money($balance) }}</strong><span>{{ $cur }}</span>
        @if ($ibanMode !== 'hide' && filled($emp->iban))<p>IBAN للتحويل <bdi class="mono">{{ $emp->iban }}</bdi></p>@endif
        <p>من {{ $moves->count() }} حركةً بإشاراتها</p></div>
    <div class="wq-entries"><h3>حركاتُ العهدة</h3>
    <ol>@forelse ($moves as $m)
        @php $reversed = ! empty($m->meta['reversed_at'] ?? null); $up = (int) $m->sign > 0; @endphp
        <li class="{{ $up ? 'in' : 'out' }} {{ $reversed ? 'off' : '' }}">
            <time class="mono">{{ optional($m->at)->format('Y-m-d') }}</time>
            <div><b>{{ $kinds[$m->kind] ?? $m->kind }}</b><small>{{ ['approved' => 'معتمد', 'pending' => 'بانتظار الاعتماد', 'rejected' => 'مرفوض'][$m->approval_state] ?? $m->approval_state }}@if ($m->reverses_id)، عكس@endif @if ($m->entry_id)، مُرحَّل@endif @if ($reversed)، مُعكَس@endif</small></div>
            <bdi class="mono">{{ $up ? '+' : '−' }} {{ $money($m->amount) }}</bdi>
            {{-- عكسٌ (step-up) لحركةٍ مُرحَّلةٍ ليست عكساً ولم تُعكَس بعد --}}
            @if ($canReverse && $m->posted_at && ! $m->reverses_id && ! $reversed)
                <form method="POST" action="{{ route('custody.wallet.reverse', $m->id) }}" data-confirm-native="عكسُ الحركة يُنشئ قيداً معاكساً ويتطلّب تأكيدَ الهوية — متابعة؟">
                    @csrf<input type="hidden" name="reason" value="تصحيحُ حركةٍ خاطئة"><button class="btn ghost xs dn" type="submit">اعكس</button></form>
            @endif
        </li>
    @empty<li class="z">لا حركاتٍ بعد.</li>@endforelse</ol></div>
</section>
