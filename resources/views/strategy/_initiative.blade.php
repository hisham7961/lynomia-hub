{{-- نموذجُ مبادرة. يتوقع $i (أو null) و$post و$was و$people و$goals و$objectives و$coin و$money --}}
@php $k = $i?->key; $old = fn (string $f, $now = null) => $was('initiatives', $k, $f, $now); $chosen = (array) $old('goals', $i?->goals ?? []); @endphp
<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="initiatives">@if ($k)<input type="hidden" name="key" value="{{ $k }}">@endif
    <label>المبادرة<input class="inp" name="name" maxlength="200" value="{{ $old('name', $i?->name) }}" required></label>
    <label>المسؤول<select class="inp" name="person_id"><option value="">غير محدد</option>@foreach ($people as $id => $n)<option value="{{ $id }}" @selected($old('person_id', $i?->person_id) === $id)>{{ $n }}</option>@endforeach</select></label>
    <label>البداية<input class="inp mono" type="date" name="starts_on" value="{{ $old('starts_on', $i?->starts_on?->toDateString()) }}"></label>
    <label>الموعد<input class="inp mono" type="date" name="due_on" value="{{ $old('due_on', $i?->due_on?->toDateString()) }}"></label>
    @if ($money)<label>الميزانية المقترحة<input class="inp mono" name="budget" inputmode="decimal" value="{{ $old('budget', \App\Support\Insights\Strategy\PlanStanding::plain($i?->budget)) }}"></label>
    <label>العملة<select class="inp" name="currency">@foreach ($coin as $c => $l)<option value="{{ $c }}" @selected($old('currency', $i?->currency) === $c)>{{ $l }}</option>@endforeach</select></label>@endif
    <label class="wide">ما الذي نفعله؟<textarea class="inp" name="what" rows="2" maxlength="3000">{{ $old('what', $i?->what) }}</textarea></label>
    @if ($goals->isNotEmpty())<fieldset class="wide"><legend>أيَّ هدفٍ تخدم؟</legend>@foreach ($goals as $g)@isset($objectives[$g->objective_id])<label class="chk"><input type="checkbox" name="goals[]" value="{{ $g->key }}" @checked(in_array($g->key, $chosen, true))> {{ $objectives[$g->objective_id] }}</label>@endisset @endforeach</fieldset>@endif
    <button class="btn p">{{ $k ? 'احفظ المبادرة' : 'أضف المبادرة' }}</button></form>
