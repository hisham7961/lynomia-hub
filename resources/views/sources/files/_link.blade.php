{{-- «ملفات هذا المصدر» من أي شاشة تعرض مصدراً أصلُ حسابه ملفّ (`ConnectAccount::FILE`)، لمن يحمل `connect` في شركته.
     $company و$source معرّفان، و$name اسم المصدر لقارئ الشاشة --}}
<a class="btn ghost sm" href="{{ route('sources.files.index', ['company' => $company, 'source' => $source]) }}">ملفات هذا المصدر<span class="vh">: {{ $name }}</span></a>
