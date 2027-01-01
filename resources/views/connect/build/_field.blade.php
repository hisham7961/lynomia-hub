{{-- حقلٌ من خطوة. المتغيّرات: $f كما يقولها `StepForm::of` ومعه أخطاؤه. وما لا يتّسع له حقلُه يُقال أين هو --}}
@php
    $name = 'f['.$f['at'].']';
    $typed = old('f');
    $value = is_array($typed) && array_key_exists($f['at'], $typed) ? $typed[$f['at']] : $f['value'];
    $id = 'f-'.$f['at'];
    $bad = $f['faults'] !== [];
@endphp
@if ($f['as'] === 'rows')
<fieldset class="cw-rows"><legend>{{ $f['label'] }}</legend>@if ($f['hint'])<p class="wq-nil">{{ $f['hint'] }}</p>@endif
    @foreach ([...(array) $value, []] as $nth => $row)
    <details class="wq-more" @if ($row || count((array) $value) === 0) open @endif><summary>{{ $row['names.ar'] ?? '' ?: ($row['key'] ?? '' ?: 'أضف') }}</summary><div class="row">
        @foreach ($f['columns'] as $column => $label)<label>{{ $label }} <input class="inp" name="{{ $name }}[{{ $nth }}][{{ $column }}]" value="{{ hub_str($row[$column] ?? '') }}" maxlength="300" @if ($column !== 'names.ar') dir="ltr" @endif autocomplete="off"></label>@endforeach
    </div></details>
    @endforeach
    @foreach ($f['faults'] as $fault)<p class="cw-bad">{{ $fault }}</p>@endforeach
</fieldset>
@else
<label @class(['cw-wide' => in_array($f['as'], ['lines', 'pairs'], true)])>{{ $f['label'] }}@if ($f['is_needed']) <span aria-hidden="true">*</span>@endif
    @if ($f['is_elsewhere'])<input class="inp" disabled value="مكتوب في «بقية الخطوة»">
    @elseif ($f['as'] === 'one')<select class="inp" id="{{ $id }}" name="{{ $name }}" @if ($bad) aria-invalid="true" @endif><option value="">غير محدد</option>@foreach ($f['options'] as $code => $said)<option value="{{ $code }}" @selected($value === (string) $code)>{{ $said }}</option>@endforeach @if ($value !== '' && ! isset($f['options'][$value]))<option value="{{ hub_str($value) }}" selected>{{ hub_str($value) }}</option>@endif</select>
    @elseif ($f['as'] === 'flag')<select class="inp" id="{{ $id }}" name="{{ $name }}"><option value="">غير محدد</option><option value="1" @selected($value === '1')>نعم</option>@if ($value === '0')<option value="0" selected>لا</option>@endif</select>
    @elseif (in_array($f['as'], ['lines', 'pairs'], true))<textarea class="inp" id="{{ $id }}" name="{{ $name }}" rows="{{ min(8, 2 + substr_count(hub_str($value), "\n")) }}" dir="ltr" spellcheck="false" @if ($bad) aria-invalid="true" @endif>{{ hub_str($value) }}</textarea>
    @else<input class="inp" id="{{ $id }}" name="{{ $name }}" value="{{ hub_str($value) }}" @if (! str_ends_with($f['at'], '.ar')) dir="ltr" @endif @if ($f['as'] === 'number') inputmode="numeric" @endif autocomplete="off" autocapitalize="off" spellcheck="false" @if ($bad) aria-invalid="true" @endif>@endif
    @foreach ($f['faults'] as $fault)<small class="cw-bad">{{ $fault }}</small>@endforeach
    @if ($f['hint'])<small>{{ $f['hint'] }}</small>@endif</label>
@endif
