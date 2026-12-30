{{-- ═══ شريطُ أقسامِ المركزِ السبعةِ (المرحلة ٢ · W8 · §١١) ═══
     يُبنى من `AiAccess::sections()` — **مصدرُ حقيقةِ التنقّلِ الواحد**.
     وقسمٌ لا يُفتَح لهذا المستخدمِ **لا يُعرَض**: شرطُ العرضِ = شرطُ الباب. --}}
@if (! empty($sections))
<nav class="ai-rail" aria-label="أقسام مركز الذكاء">
    @foreach ($sections as $s)
        @continue (! $s['ok'])
        <a class="{{ ($section ?? '') === $s['key'] ? 'on' : '' }}"
           href="{{ route($s['route']) }}"
           @if (($section ?? '') === $s['key']) aria-current="page" @endif><i aria-hidden="true">{{ $s['icon'] }}</i>{{ $s['label'] }}</a>
    @endforeach
</nav>
@endif
