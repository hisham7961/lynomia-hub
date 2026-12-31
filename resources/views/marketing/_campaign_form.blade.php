{{-- حملةٌ جديدة أو تعديلُها — يتوقّع $company، و$c حين تُعدَّل --}}
@php $v = fn (string $k, ?string $d = '') => old('do') === 'campaign' && ! $errors->has('seen') ? hub_str(old($k)) : $d; $c = $c ?? null; @endphp
<form method="POST" action="{{ route('marketing.act') }}" class="sl-task">@csrf<input type="hidden" name="company" value="{{ $company }}">@if ($c)<input type="hidden" name="id" value="{{ $c['id'] }}"><input type="hidden" name="seen" value="{{ $c['seen'] }}">@endif
    <label>اسمُها <input class="inp" name="name" maxlength="200" required value="{{ $v('name', $c['name'] ?? '') }}"></label>
    <label>أين <input class="inp" name="place" maxlength="120" value="{{ $v('place', $c['place'] ?? '') }}" placeholder="إنستغرام"></label>
    <label>أوّلُ يوم <input class="inp" type="date" name="starts_on" required value="{{ $v('starts_on', $c['starts_on'] ?? '') }}"></label>
    <label>آخرُ يوم <input class="inp" type="date" name="ends_on" value="{{ $v('ends_on', $c['ends_on'] ?? '') }}"></label>
    <label>ميزانيّتُها قبل الضريبة <input class="inp" name="planned" inputmode="decimal" maxlength="20" value="{{ $v('planned', $c['planned'] ?? '') }}"></label>
    <label>العملة <select class="inp" name="currency" required><option value="">اختر</option>@foreach (\App\Support\Law\Terms\TermDesk::CURRENCIES as $k)<option value="{{ $k }}" @selected($v('currency', $c['currency'] ?? '') === $k)>{{ $k }}</option>@endforeach</select></label>
    <label class="wide">ما تريده منها <input class="inp" name="goal" maxlength="500" value="{{ $v('goal', $c['goal'] ?? '') }}"></label>
    <button class="btn p" name="do" value="campaign">احفظ الحملة</button></form>
