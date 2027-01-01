{{-- النقدُ المحجوز: يُقرأ مع النقد، ويكتبه من يحرّر البنوك --}}
@use('App\Support\Metrics\Books\HeldCash')
@php $may = HeldCash::mayWrite(auth()->user(), (string) $f['company']); $bad = $errors->hasAny(['amount', 'reason', 'note', 'from', 'until']); @endphp
@if ($c['holds'] || $may)
<details class="sl-table" @if ($bad) open @endif><summary>النقد المحجوز</summary>
    @if ($c['holds'])<ul class="dfr-top">@foreach ($c['holds'] as $h)<li><span>{{ $h['reason'] }}، {{ $h['note'] }}<small class="sub"> من {{ $on($h['from']) }}@if ($h['until']) إلى {{ $on($h['until']) }}@endif{{ $h['now'] ? '' : '، لم يبدأ' }}@if ($h['ended'])، أُنهي في {{ $on($h['ended']) }}@endif</small></span>
        <bdi dir="ltr">{{ $money($h['amount']) }}</bdi>@if ($may && ! $h['ended'])<form method="POST" action="{{ route('companybooks.hold') }}" data-confirm="ينتهي الحجزُ ويعود المبلغُ إلى المتاح. نكمل؟">@csrf<input type="hidden" name="company" value="{{ $f['company'] }}"><input type="hidden" name="end" value="{{ $h['id'] }}"><button class="btn xs">أنهِه</button></form>@endif</li>@endforeach</ul>
    @else<p class="dfr-was">لا نقدَ محجوز.</p>@endif
    @if ($may)<form method="POST" action="{{ route('companybooks.hold') }}" class="fg">@csrf<input type="hidden" name="company" value="{{ $f['company'] }}">
        <div class="fld"><label for="ch-a">المبلغ ({{ $cur }})</label><input class="inp" id="ch-a" name="amount" inputmode="decimal" dir="ltr" required value="{{ hub_str(old('amount')) }}"></div>
        <div class="fld"><label for="ch-r">السبب</label><select class="inp" id="ch-r" name="reason" required>@foreach (HeldCash::REASONS as $k => $n)<option value="{{ $k }}" @selected(hub_str(old('reason')) === $k)>{{ $n }}</option>@endforeach</select></div>
        <div class="fld"><label for="ch-n">لماذا، وفي أيِّ حساب</label><input class="inp" id="ch-n" name="note" maxlength="300" required value="{{ hub_str(old('note')) }}"></div>
        <div class="fld"><label for="ch-f">من يوم</label><input class="inp" id="ch-f" type="date" name="from" required value="{{ hub_str(old('from')) ?: today()->toDateString() }}"></div>
        <div class="fld"><label for="ch-u">إلى يوم (إن عُرف)</label><input class="inp" id="ch-u" type="date" name="until" value="{{ hub_str(old('until')) }}"></div>
        <div class="fld"><button class="btn">احجز المبلغ</button></div></form>
    @if ($bad)<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif @endif
</details>
@endif
