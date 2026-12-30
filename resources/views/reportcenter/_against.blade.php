{{-- «الفترة السابقة، من … إلى …»: التاريخان لا ينكسران على سطرين. $against --}}
@php [$mode, $days] = explode('، ', (string) $against, 2) + [1 => '']; @endphp
{{ $mode }}، <span>{{ $days }}</span>
