{{-- ما لا يذكره الجدول فيكتبه شخص مرة للأسطر كلها: $asked من {@see \App\Support\Connect\Files\Screens\OneFile} --}}
@foreach ($asked as $key => $one)
<label>{{ $one['label'] }}
    @if ($one['words'])<select class="inp" id="f-given.{{ $key }}" name="given[{{ $key }}]"><option value="">اختر</option>@foreach ($one['words'] as $k => $name)<option value="{{ $k }}" @selected($one['is'] === (string) $k)>{{ $name }}</option>@endforeach</select>
    @else<input class="inp" id="f-given.{{ $key }}" name="given[{{ $key }}]" value="{{ $one['is'] }}" maxlength="200" dir="{{ in_array($one['type'], ['text', 'private'], true) ? 'auto' : 'ltr' }}" autocomplete="off" @if ($one['type'] === 'day') type="date" @elseif (in_array($one['type'], ['money', 'rate', 'quantity', 'decimal', 'integer'], true)) inputmode="decimal" @endif>@endif
</label>
@endforeach
