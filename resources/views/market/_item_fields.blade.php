{{-- ما يعرّف الصنف. يتوقع $i (صفٌّ أو null) و$was --}}
@php use App\Support\Insights\Strategy\Market\PriceBeside; @endphp
<label>اسم الصنف عندهم<input class="inp" name="name" maxlength="200" value="{{ $was('name', $i['name'] ?? '') }}" required></label>
<label>الحجم أو العدد<input class="inp" name="size" maxlength="80" value="{{ $was('size', $i['size'] ?? '') }}" placeholder="100 مل"></label>
<label>الدفع<select class="inp" name="period">@foreach (PriceBeside::PERIODS as $k => $l)<option value="{{ $k }}" @selected($was('period', $i['period'] ?? 'once') === $k)>{{ $l }}</option>@endforeach</select></label>
