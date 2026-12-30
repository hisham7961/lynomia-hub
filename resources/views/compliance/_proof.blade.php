{{-- دليلُ السجلّ وحكمُه — يتوقّع $row و$module. لا يظهر لشركةٍ لم يُفعَّل لها «الالتزامُ بدليله» --}}
@php
    use App\Support\Insights\Duties\{DutyBook, DutyJudge, Proof, RiskBook};
    use App\Support\Insights\Decisions\Evidence;
    $pfU = auth()->user();
    $pfCo = (string) \App\Support\Platform\RecordCompany::of($module, $row);
    $pfDuty = $module === 'issues' ? null : DutyBook::one($pfU, $module, $row);
    $pfOn = $pfDuty || ($module === 'issues' && $row->kind === 'خطر' && $pfCo !== '' && RiskBook::companies($pfU, [$pfCo]) !== []);
@endphp
@if ($pfOn)
@php
    $pfEv = Proof::read($pfU, $module, $row);
    $pfMay = ! $row->trashed() && Proof::mayAttach($pfU, $module, $row);
    $pfMove = $pfMay && Proof::mayMove($pfU, $module, $row);
    $pfTo = route('compliance.proof', [$module, $row->id]);
@endphp
<section class="wq-box" id="proof"><h4>{{ $module === 'issues' ? 'ما يثبت معالجةَ الخطر' : 'الدليل والحالة' }}</h4>
@if ($pfDuty)
    <p class="wq-say {{ DutyJudge::TONES[$pfDuty['state']] }}"><b>{{ DutyJudge::STATES[$pfDuty['state']] }}.</b> {{ $pfDuty['why'] }}@if ($pfDuty['deadline'])، والموعدُ <span class="mono">{{ $pfDuty['deadline'] }}</span>@endif.@if ($pfDuty['claim']) {{ $pfDuty['claim'] }}.@endif</p>
    @foreach ($pfDuty['notes'] as $x)<p class="wq-nil">{{ $x }}</p>@endforeach
@else
    <p class="wq-nil">{{ \App\Support\Insights\Duties\RiskClosure::WHY }}</p>
@endif
@if ($pfEv['rows']->isEmpty() && ! $pfEv['withheld'])<p class="wq-nil">لم يُسند إليه دليلٌ بعد.</p>@endif
@if ($pfEv['rows']->isNotEmpty())<div class="wq-proof"><div class="supports">@foreach ($pfEv['rows'] as $e)
    <article class="{{ $e['stale'] ? 'old' : '' }}">@if ($e['link'])<a href="{{ $e['link'] }}">{{ $e['label'] }}</a>@else<b>{{ $e['label'] ?? Evidence::kindLabel($e['kind']) }}</b>@endif
        @if ($e['statement'])<p>{{ $e['statement'] }}</p>@endif
        <small>@if ($e['seen_on'])مؤرَّخٌ <span class="mono">{{ $e['seen_on']->toDateString() }}</span>@else أُسند <span class="mono">{{ $e['added_at']->toDateString() }}</span>@endif، {{ $e['valid_until'] ? 'سارٍ حتى ' . $e['valid_until']->toDateString() : 'بلا تاريخ انتهاء' }}</small>
        @if ($e['stale'])<em>{{ $e['stale'] }}</em>@endif
        @if ($pfMay && $e['can_withdraw'])<form method="POST" action="{{ $pfTo }}">@csrf<input type="hidden" name="do" value="withdraw"><input type="hidden" name="evidence" value="{{ $e['id'] }}"><button class="btn ghost xs" data-confirm="سحب هذا الدليل؟ يبقى الملفُّ في مرفقات السجلّ.">اسحبه</button></form>@endif</article>@endforeach</div></div>@endif
@if ($pfEv['withheld'])<p class="wq-nil">وله دليلٌ لا تسمح صلاحيتُك بعرضه.</p>@endif
@if ($pfMay)
    <details class="wq-more" @if ($errors->hasAny(['file', 'issued_at', 'valid_until', 'next_due', 'note'])) open @endif><summary>ارفع دليلاً</summary><form method="POST" action="{{ $pfTo }}" enctype="multipart/form-data" class="wq-invite">@csrf<input type="hidden" name="do" value="file">
        <label>الملف<input class="inp" type="file" name="file" required></label><label>تاريخ الوثيقة (يلزم إن لم يكن لها انتهاء)<input class="inp mono" type="date" name="issued_at" max="{{ today()->toDateString() }}" value="{{ old('issued_at') }}"></label>
        <label>سارٍ حتى (إن كان له انتهاء)<input class="inp mono" type="date" name="valid_until" value="{{ old('valid_until') }}"></label>
        @if ($pfMove)<label>الموعد القادم للالتزام<input class="inp mono" type="date" name="next_due" value="{{ old('next_due') }}"></label>@endif
        <label>ملاحظة<input class="inp" name="note" maxlength="300" value="{{ old('note') }}"></label><button class="btn p">أسنِد الملف</button></form></details>
    <details class="wq-more" @if ($errors->hasAny(['link', 'seen_on'])) open @endif><summary>اربط سجلّاً في النظام</summary><form method="POST" action="{{ $pfTo }}" class="wq-invite">@csrf<input type="hidden" name="do" value="link">
        <label>رابطُ السجلّ<input class="inp ltr" name="link" maxlength="500" value="{{ old('link') }}" required></label><label>تاريخُه (إن لم يكن في سجلّه)<input class="inp mono" type="date" name="seen_on" max="{{ today()->toDateString() }}"></label><label>سارٍ حتى<input class="inp mono" type="date" name="valid_until"></label><button class="btn p">أسنِد السجلّ</button></form></details>
    @if ($errors->any())<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
@endif
</section>
@endif
