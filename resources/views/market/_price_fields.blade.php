{{-- السعرُ ويومُه ورابطه. يتوقع $was و$need (أيلزم السعر؟) و$url (اختياريّ) --}}
@php use App\Support\Insights\Strategy\Market\RivalDesk; use App\Support\Money\CurrencyCode; @endphp
<label>السعر<input class="inp mono" name="amount" inputmode="decimal" value="{{ $was('amount') }}" @required($need)></label>
<label>العملة<select class="inp" name="currency">@foreach (RivalDesk::CURRENCIES as $c)<option value="{{ $c }}" @selected($was('currency', CurrencyCode::iso((string) setting('app.currency', 'د.ك'))) === $c)>{{ CurrencyCode::label($c) }}</option>@endforeach</select></label>
<label>رأيته يوم<input class="inp mono" type="date" name="seen_on" max="{{ today()->toDateString() }}" value="{{ $was('seen_on', today()->toDateString()) }}" @required($need)></label>
<label>رابط الصفحة التي فيها السعر<input class="inp mono" type="url" name="price_url" maxlength="500" value="{{ $was('price_url', $url ?? '') }}" placeholder="https://" @required($need)></label>
