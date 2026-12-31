{{-- نصُّ نسخةٍ من ورقة الدخول. يتوقع $p --}}
<dl><div><dt>بماذا ندخل</dt><dd>{{ $p['offer'] }}</dd></div>
    @foreach (['open', 'done', 'none'] as $state)@foreach ($p['asks'] as $a)@if ($a['state'] === $state)<div><dt>{{ $a['label'] }}</dt><dd><span class="bdg {{ ['open' => 'wn', 'done' => 'ok', 'none' => ''][$state] }}">{{ $a['state_label'] }}</span> {{ $a['note'] }}</dd></div>@endif @endforeach @endforeach
    <div><dt>متى نتوقف</dt><dd>@forelse ($p['stops'] as $s){{ $s }}@if (! $loop->last)<br>@endif @empty<span class="bdg wn">لم يُكتب</span>@endforelse</dd></div>
    @if ($p['note'])<div><dt>ملاحظة</dt><dd>{{ $p['note'] }}</dd></div>@endif</dl>
