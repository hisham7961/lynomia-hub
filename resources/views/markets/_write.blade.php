{{-- كتابةُ نسخةٍ من ورقة الدخول. تبدأ بما في النسخة السابقة. يتوقع $was و$p (أو null) و$m و$post --}}
@php
    use App\Support\Insights\Strategy\Entry\Questions;
    $given = array_column($p['asks'] ?? [], null, 'key');
@endphp
<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="paper"><input type="hidden" name="market" value="{{ $m['id'] }}"><input type="hidden" name="on" value="{{ $p['version'] ?? 0 }}">
    <label class="wide">بماذا ندخل، ولمن؟<textarea class="inp" name="offer" rows="2" maxlength="2000" required>{{ $was('offer', $p['offer'] ?? '') }}</textarea></label>
    @foreach (Questions::ASKS as $k => $label)<div class="wq-invite wide">
        <label>{{ $label }}<select class="inp" name="asks[{{ $k }}][state]">@foreach (Questions::ASK_STATES as $s => $n)<option value="{{ $s }}" @selected($was("asks.{$k}.state", $given[$k]['state'] ?? 'open') === $s)>{{ $n }}</option>@endforeach</select></label>
        <label>كيف حُسم، أو ما ينقصه<input class="inp" name="asks[{{ $k }}][note]" maxlength="200" value="{{ $was("asks.{$k}.note", $given[$k]['note'] ?? '') }}"></label></div>
    @endforeach
    <label class="wide">متى نتوقف؟ سطرٌ لكلِّ حدّ<textarea class="inp" name="stops" rows="3" maxlength="2000" placeholder="إن لم نبع 50 طلباً في الشهر الرابع">{{ $was('stops', implode("\n", $p['stops'] ?? [])) }}</textarea></label>
    <label class="wide">ملاحظة<textarea class="inp" name="note" rows="2" maxlength="2000">{{ $was('note', $p['note'] ?? '') }}</textarea></label>
    <button class="btn p">احفظ نسخةً</button></form>
