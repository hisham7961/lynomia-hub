{{-- «ملفات هذا المصدر» من الشاشة التي تعرض حساباً أصلُه ملفّ، لمن يحمل `connect` في شركته. $company معرّفها، و$sources أسماءُ مصادره
     بمعرّفها: وحيث هي عدّةٌ تُفتح ملفّاتُ الشركة، وفيها يُختار المصدر --}}
@php $only = count($sources) === 1 ? (string) array_key_first($sources) : null; @endphp
<a class="btn ghost sm" href="{{ route('sources.files.index', ['company' => $company] + ($only === null ? [] : ['source' => $only])) }}">{{ $only === null ? 'ملفات هذه المصادر' : 'ملفات هذا المصدر' }}<span class="vh">: {{ implode('، ', $sources) }}</span></a>
