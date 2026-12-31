{{-- خطّةُ تجربة — يتوقّع $company و$names، و$e حين تُعدَّل --}}
@php use App\Support\Marketing\MarketDesk; $v = fn (string $k, $d = '') => old('do') === 'plan' && ! $errors->has('seen') ? hub_str(old($k)) : $d; $e = $e ?? null; @endphp
<form method="POST" action="{{ route('marketing.act') }}" class="sl-task mk-p">@csrf<input type="hidden" name="company" value="{{ $company }}">@if ($e)<input type="hidden" name="id" value="{{ $e['id'] }}"><input type="hidden" name="seen" value="{{ $e['seen'] }}">@endif
    <label>اسمُها <input class="inp" name="name" maxlength="200" required value="{{ $v('name', $e['title'] ?? '') }}"></label>
    <label>الحملة <select class="inp" name="campaign"><option value="">بلا حملة</option>@foreach ($names as $k => $n)<option value="{{ $k }}" @selected($v('campaign', $e['campaign']['id'] ?? '') === $k)>{{ $n }}</option>@endforeach</select></label>
    <label class="wide">ما تريد أن تعرفه <input class="inp" name="question" maxlength="500" required value="{{ $v('question', $e['question'] ?? '') }}" placeholder="هل يزيد الشحنُ المجانيُّ من يشتري؟"></label>
    <label class="wide">ما الذي يتغيّر لمن تصله <input class="inp" name="changed" maxlength="500" required value="{{ $v('changed', $e['changed'] ?? '') }}"></label>
    <label>ما يُعدّ <select class="inp" name="measure" required><option value="">اختر</option>@foreach (MarketDesk::MEASURES as $k => $n)<option value="{{ $k }}" @selected($v('measure', $e['measure'] ?? '') === $k)>{{ $n }}</option>@endforeach</select></label>
    <label>أقلُّ عددٍ في كلِّ مجموعة <input class="inp" name="least_people" inputmode="numeric" maxlength="9" required value="{{ $v('least_people', $e['least_people'] ?? '') }}"></label>
    <label>كيف يُترك من لا تصله <select class="inp" name="control" required>@foreach (MarketDesk::CONTROLS as $k => $n)<option value="{{ $k }}" @selected($v('control', $e['control'] ?? '') === $k)>{{ $n }}</option>@endforeach</select></label>
    <label class="mk-c">كم في المئة يُترك <input class="inp" name="left_out_percent" inputmode="numeric" maxlength="2" value="{{ $v('left_out_percent', $e['left_out_percent'] ?? '') }}"></label>
    <label class="wide">من يُترك وكيف <input class="inp" name="control_how" maxlength="500" required value="{{ $v('control_how', $e['control_how'] ?? '') }}"></label>
    <label>أوّلُ يوم <input class="inp" type="date" name="starts_on" required value="{{ $v('starts_on', $e['starts_on'] ?? '') }}"></label>
    <label>آخرُ يوم <input class="inp" type="date" name="ends_on" required value="{{ $v('ends_on', $e['ends_on'] ?? '') }}"></label>
    <button class="btn p" name="do" value="plan">احفظ الخطّة</button></form>
