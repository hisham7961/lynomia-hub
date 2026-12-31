{{-- تعريفُ السوق. يتوقع $was و$m (أو null) --}}
<label>السوق<input class="inp" name="name" maxlength="120" required value="{{ $was('name', $m['name'] ?? '') }}" placeholder="متاجر الرياض"></label>
<label>البلد<input class="inp" name="country" maxlength="60" list="mk-countries" value="{{ $was('country', $m['country'] ?? '') }}"></label>
<label>نبيع فيه<select class="inp" name="buyers">@foreach (\App\Support\Insights\Strategy\Entry\Questions::BUYERS as $k => $n)<option value="{{ $k }}" @selected($was('buyers', $m['buyers'] ?? 'both') === $k)>{{ $n }}</option>@endforeach</select></label>
<label class="wide">ما الذي يدخل فيه؟<input class="inp" name="about" maxlength="500" value="{{ $was('about', $m['about'] ?? '') }}" placeholder="المتاجر الصغيرة التي تبيع بالإنترنت"></label>
@include('market._countries')
