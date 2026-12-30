{{-- عمرُ الرقم: `$m` من `AskFigures::shape`. والتاريخُ معزولُ الاتّجاه كغيره في هذه القائمة --}}
@php($said = preg_replace('/\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2})?/', '<bdi dir="ltr">$0</bdi>', e($m['as_of_text'])))
@if (in_array($m['age'], ['late', 'unknown'], true))<span class="bdg wn">{!! $said !!}</span>@else{!! $said !!}@endif
