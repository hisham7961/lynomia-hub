{{-- ما يُكتب إن عُرف. يتوقع $was و$i (صفٌّ أو null) و$box (صنفُ الصفّ في نموذجه) و$parts: أيُّ الجزأين --}}
@php
    use App\Support\Insights\Strategy\Market\PriceBeside;
    $names = [...in_array('item', $parts, true) ? ['country', 'url'] : [], ...in_array('price', $parts, true) ? ['kind', 'tax', 'ends_on', 'note'] : []];
    $typed = array_filter($names, fn ($n) => filled($was($n)) && ! in_array($was($n), ['list', 'unknown'], true));
@endphp
<details class="wq-more wide" @if ($typed) open @endif><summary>{{ $parts === ['item'] ? 'البلد والرابط' : 'نوع السعر وضريبته وغيرُ ذلك' }}</summary><div class="{{ $box }}">
    @if (in_array('item', $parts, true))<label>البلد<input class="inp" name="country" maxlength="60" list="mk-countries" value="{{ $was('country', $i['country'] ?? '') }}"></label>
    <label>رابط الصنف<input class="inp mono" type="url" name="url" maxlength="500" value="{{ $was('url', $i['url'] ?? '') }}" placeholder="https://"></label>@endif
    @if (in_array('price', $parts, true))<label>نوع السعر<select class="inp" name="kind">@foreach (PriceBeside::KINDS as $k => $l)<option value="{{ $k }}" @selected($was('kind', 'list') === $k)>{{ $l }}</option>@endforeach</select></label>
    <label>الضريبة<select class="inp" name="tax">@foreach (PriceBeside::TAXES as $k => $l)<option value="{{ $k }}" @selected($was('tax', 'unknown') === $k)>{{ $l }}</option>@endforeach</select></label>
    <label>ينتهي العرض<input class="inp mono" type="date" name="ends_on" value="{{ $was('ends_on') }}"></label>
    <label>ملاحظة<input class="inp" name="note" maxlength="500" value="{{ $was('note') }}"></label>@endif</div></details>
@once<datalist id="mk-countries">@foreach (['الكويت', 'السعودية', 'الإمارات', 'قطر', 'البحرين', 'عُمان', 'مصر', 'الأردن'] as $c)<option value="{{ $c }}"></option>@endforeach</datalist>@endonce
