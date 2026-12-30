@extends('layouts.app')
@section('title', 'عهدة الموظف: ' . $emp->name)
@section('content')
@php $canEdit = hub_can(auth()->user(), 'custody', 'e'); $canApprove = hub_can(auth()->user(), 'custody', 'approve'); @endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico">💰</span><div><h2>عهدةُ {{ $emp->name }}</h2><p>محفظةٌ ماليّة، منفصلةٌ عن عهدة الأجهزة</p></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('custody.wallet.center') }}">مركز العهدة</a>
    <a class="btn ghost sm" href="{{ route('m.show', ['hr', $emp->id]) }}">ملفُّ الموظف</a>
</div>
@if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if (session('err'))<div class="flash bad">{{ session('err') }}</div>@endif
@if ($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif

@include('custody-wallet._wallet', ['emp' => $emp, 'moves' => $moves, 'balance' => $balance, 'cur' => $cur])

@if ($canEdit)
<section class="wq-teller"><h3>سجّل حركة</h3>
        <details name="wq-move"><summary>سلفة</summary>
        <form method="POST" action="{{ route('custody.wallet.advance') }}">
            @csrf
            <input type="hidden" name="employee_id" value="{{ $emp->id }}">
            
            <label for="wm0">المبلغ ({{ $cur }})</label><input class="inp ltr" id="wm0" type="number" step="0.001" min="0" name="amount" required>
            <input class="inp" type="text" name="note" aria-label="ملاحظة (اختياري)" placeholder="ملاحظة (اختياري)">
            <button class="btn sm" type="submit">تسجيلُ سلفة</button>
        </form></details>
        <details name="wq-move"><summary>شحنٌ من بنك</summary>
        <form method="POST" action="{{ route('custody.wallet.charge') }}">
            @csrf
            <input type="hidden" name="employee_id" value="{{ $emp->id }}">
            
            <label for="wm1">المبلغ ({{ $cur }})</label><input class="inp ltr" id="wm1" type="number" step="0.001" min="0" name="amount" required>
            <select class="inp" aria-label="البنك" name="bank_id" required>
                <option value="">— اختر البنك —</option>
                @foreach ($banks as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach
            </select>
            <button class="btn sm" type="submit">شحنُ العهدة</button>
        </form></details>
        <details name="wq-move"><summary>سداد</summary>
        <form method="POST" action="{{ route('custody.wallet.repayment') }}">
            @csrf
            <input type="hidden" name="employee_id" value="{{ $emp->id }}">
            
            <label for="wm2">المبلغ ({{ $cur }})</label><input class="inp ltr" id="wm2" type="number" step="0.001" min="0" name="amount" required>
            <button class="btn sm" type="submit">تسجيلُ سداد</button>
        </form></details>
        <details name="wq-move"><summary>تحويلٌ إلى موظف</summary>
        <form method="POST" action="{{ route('custody.wallet.transfer') }}">
            @csrf
            <input type="hidden" name="from_id" value="{{ $emp->id }}">
            
            <label for="wm3">المبلغ ({{ $cur }})</label><input class="inp ltr" id="wm3" type="number" step="0.001" min="0" name="amount" required>
            <select class="inp" aria-label="الموظفُ المستلِم" name="to_id" required>
                <option value="">— الموظفُ المستلِم —</option>
                @foreach ($peers as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach
            </select>
            <button class="btn sm" type="submit">تحويلُ العهدة</button>
        </form></details>
        <details name="wq-move"><summary>خصمُ سلفةٍ من الراتب</summary>
        <form method="POST" action="{{ route('custody.wallet.deduction') }}">
            @csrf
            
            <select class="inp" aria-label="سطرُ المسيّر" name="line_id" required>
                <option value="">— سطرُ مسيّرٍ بسلفة —</option>
                @foreach ($advLines as $l)<option value="{{ $l->id }}">سلفة {{ number_format((float) $l->advance, 3) }}</option>@endforeach
            </select>
            <button class="btn sm" type="submit">مصالحةُ السلفة</button>
        </form></details>
        <details name="wq-move"><summary>تسويةٌ ختامية</summary>
        <form method="POST" action="{{ route('custody.wallet.settlement') }}">
            @csrf
            <input type="hidden" name="employee_id" value="{{ $emp->id }}">
            
            <div class="wq-nil">تُصفّر الرصيدَ الحاليّ إلى صفر</div>
            <button class="btn ghost sm" type="submit">تسويةٌ إلى صفر</button>
        </form></details>
</section>
@endif
@if ($canApprove)
<section class="wq-teller"><h3>باعتمادٍ وتأكيدِ هوية</h3>
        <details name="wq-move"><summary>مصروفٌ باعتماد</summary>
        <form method="POST" action="{{ route('custody.wallet.expense') }}">
            @csrf
            <input type="hidden" name="employee_id" value="{{ $emp->id }}">
            
            <label for="wm6">المبلغ ({{ $cur }})</label><input class="inp ltr" id="wm6" type="number" step="0.001" min="0" name="amount" required>
            <input class="inp" type="text" name="receipt_id" aria-label="معرّفُ الإيصال المرفق" placeholder="معرّفُ الإيصال المرفق" required>
            <button class="btn sm" type="submit">اعتمادُ المصروف</button>
        </form></details>
        <details name="wq-move"><summary>تصحيحٌ يدويّ</summary>
        <form method="POST" action="{{ route('custody.wallet.correct') }}">
            @csrf
            <input type="hidden" name="employee_id" value="{{ $emp->id }}">
            
            <label for="wm7">المبلغ ({{ $cur }})</label><input class="inp ltr" id="wm7" type="number" step="0.001" min="0" name="amount" required>
            <select class="inp" aria-label="الاتجاه" name="sign"><option value="1">زيادة</option><option value="-1">نقص</option></select>
            <input class="inp" type="text" name="reason" required aria-label="سببُ التصحيح الموثَّق" placeholder="سببُ التصحيح الموثَّق">
            <button class="btn dn sm" type="submit">تسجيلُ تصحيح</button>
        </form></details>
    <p class="wq-nil">عكسُ حركةٍ مُرحَّلةٍ يُنشئ قيداً معاكساً، ويُطلَب من صفّها في الكشف أعلاه.</p>
</section>
@endif
@endsection
