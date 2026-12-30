{{-- نموذجُ خيارٍ في قضية قرار. يتوقع $o (الخيار أو null) و$post --}}
@php use App\Support\Insights\Decisions\Criteria; $was = fn (string $k) => old('do') === 'option' && old('option') === ($o?->id) ? old($k) : $o?->$k; @endphp
<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="option">@if ($o)<input type="hidden" name="option" value="{{ $o->id }}">@endif
    <label>الخيار<input class="inp" name="name" maxlength="200" value="{{ $was('name') }}" required></label>
    <label>الصافي المتوقع خلال سنة<input class="inp mono" name="gain" inputmode="decimal" value="{{ $was('gain') }}"></label>
    <label>والصافي في الحالة السيئة<input class="inp mono" name="worst" inputmode="decimal" value="{{ $was('worst') }}"></label>
    <label>النقد اللازم عند أدنى نقطة<input class="inp mono" name="cash_need" inputmode="decimal" value="{{ $was('cash_need') }}"></label>
    @foreach (Criteria::STATED as $k => $said)<label>{{ Criteria::LABELS[$k] }}<select class="inp" name="{{ $k }}"><option value="">لا نعرف بعد</option>@foreach ($said as $v => [, $l])<option value="{{ $v }}" @selected($was($k) === $v)>{{ $l }}</option>@endforeach</select></label>@endforeach
    <label>أشد المخاطر<input class="inp" name="risk" maxlength="300" value="{{ $was('risk') }}"></label>
    @foreach (['risk_likelihood' => 'احتماله', 'risk_effect' => 'أثره'] as $k => $l)<label>{{ $l }}<select class="inp" name="{{ $k }}"><option value="">—</option>@foreach (Criteria::GRADES as $v => $g)<option value="{{ $v }}" @selected($was($k) === $v)>{{ $g }}</option>@endforeach</select></label>@endforeach
    <label>ملاحظة<textarea class="inp" name="note" rows="2" maxlength="2000">{{ $was('note') }}</textarea></label>
    <button class="btn p">احفظ الخيار</button>
</form>
@if ($o)<form method="POST" action="{{ $post }}" class="wq-do">@csrf<input type="hidden" name="do" value="drop"><input type="hidden" name="option" value="{{ $o->id }}"><button class="btn ghost sm" data-confirm="حذف هذا الخيار ودليله من الجولة؟">احذف الخيار</button></form>@endif
