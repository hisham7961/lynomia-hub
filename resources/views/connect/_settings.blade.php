{{-- ما يُكتب ليُعرف الحساب عند المزوّد. المتغيّرات: $fields، $is (المكتوبُ الآن)، $isLoose (يُحفظ ولو نقص) --}}
@foreach ($fields as $f)
    @php $value = old('settings.'.$f['key'], $is[$f['key']] ?? ''); $value = is_scalar($value) ? (string) $value : ''; @endphp
    <label>{{ $f['name'] }}@if ($f['is_optional']) (اختياري)@endif
        @if ($f['one_of'])<select class="inp" id="f-settings.{{ $f['key'] }}" name="settings[{{ $f['key'] }}]"><option value="">اختر</option>@foreach ($f['one_of'] as $its)<option value="{{ $its }}" @selected($value === (string) $its)>{{ \App\Support\Connect\Said::of('choices', (string) $its) }}</option>@endforeach</select>
        @else<input class="inp" id="f-settings.{{ $f['key'] }}" name="settings[{{ $f['key'] }}]" value="{{ $value }}" dir="ltr" maxlength="300" @if ($f['example']) placeholder="{{ $f['example'] }}" @endif autocomplete="off" autocapitalize="off" spellcheck="false" @required(! ($isLoose ?? false) && ! $f['is_optional'])>@endif
        @if ($f['says'])<small>{{ $f['says'] }}</small>@endif</label>
@endforeach
