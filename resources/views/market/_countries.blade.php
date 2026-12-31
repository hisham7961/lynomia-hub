{{-- بلادٌ تُقترح في حقل البلد، ويُكتب غيرُها --}}
@once<datalist id="mk-countries">@foreach (['الكويت', 'السعودية', 'الإمارات', 'قطر', 'البحرين', 'عُمان', 'مصر', 'الأردن'] as $c)<option value="{{ $c }}"></option>@endforeach</datalist>@endonce
