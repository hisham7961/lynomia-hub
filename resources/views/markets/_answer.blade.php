{{-- جوابٌ يُكتب لسؤال. يتوقع $q (صفُّ السؤال) و$m و$post --}}
@php
    use App\Support\Insights\Strategy\Entry\Questions;
    use App\Support\Insights\Strategy\Market\RivalDesk;
    use App\Support\Money\CurrencyCode;
    [, $type, $counts, $year] = Questions::ALL[$q['key']];
    $was = fn (string $f, $d = null) => old('do') === 'fact' && old('question') === $q['key'] ? old($f) : $d;
@endphp
<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="fact"><input type="hidden" name="market" value="{{ $m['id'] }}"><input type="hidden" name="question" value="{{ $q['key'] }}">
    @if ($type === 'text')<label class="wide">الجواب<textarea class="inp" name="body" rows="2" maxlength="2000" required>{{ $was('body') }}</textarea></label>
    @else<label>{{ ['money' => 'المبلغ', 'percent' => 'النسبة ٪', 'count' => 'العدد', 'days' => 'الأيّام'][$type] }}<input class="inp mono" name="number" inputmode="decimal" required value="{{ $was('number') }}"></label>
    <label>إلى، إن كان مدى<input class="inp mono" name="number_to" inputmode="decimal" value="{{ $was('number_to') }}"></label>
    @if ($type === 'money')<label>العملة<select class="inp" name="currency">@foreach (RivalDesk::CURRENCIES as $c)<option value="{{ $c }}" @selected($was('currency', CurrencyCode::iso((string) setting('app.currency', 'د.ك'))) === $c)>{{ CurrencyCode::label($c) }}</option>@endforeach</select></label>@endif
    @if ($year)<label>عن أيِّ عام<input class="inp mono" name="year" inputmode="numeric" maxlength="4" required value="{{ $was('year', today()->year - 1) }}"></label>@endif
    <label class="wide">{{ $counts }}<input class="inp" name="counts" maxlength="200" required value="{{ $was('counts') }}"></label>@endif
    <label>من أين الجواب<select class="inp" name="kind">@foreach (Questions::kinds($q['key']) as $k => $n)<option value="{{ $k }}" @selected($was('kind') === $k)>{{ $n }}</option>@endforeach</select></label>
    <label>{{ in_array($q['key'], Questions::ONLY_ASSUMED, true) ? 'على أيِّ أساس' : 'اسمُ المصدر، أو من قاله، أو أساسُ الافتراض' }}<input class="inp" name="source" maxlength="200" required value="{{ $was('source') }}"></label>
    <label>رابطُه<input class="inp mono" type="url" name="url" maxlength="500" value="{{ $was('url') }}" placeholder="https://"></label>
    <label>اطّلعتَ عليه يوم<input class="inp mono" type="date" name="seen_on" required max="{{ today()->toDateString() }}" value="{{ $was('seen_on', today()->toDateString()) }}"></label>
    <button class="btn p">احفظ الجواب</button></form>
