{{-- ما اقتُرح من ملفّ الكتاب، فوق نموذج التعديل. $read من `LetterReading::of` --}}
<div class="card" data-letter-read style="border-inline-start:4px solid var(--acc, #2a7ae2)">
    @if ($read['why'])<b>{{ $read['why'] }}</b>
    @else
    <b>{{ $read['fill'] === [] ? 'قُرئ «' . $read['name'] . '»، ولم يُملأ منه شيء' : 'مُلئ النموذجُ من «' . $read['name'] . '». راجِع كلَّ قيمةٍ على سطرها، ثم احفظ. لم يُحفظ شيءٌ بعد.' }}</b>
    <ul class="sub">
        @foreach ($read['items'] as $i)<li>{{ $i['label'] }}: @if ($i['value'] !== null)<b><bdi>{{ $i['value'] }}</bdi></b>@endif @if ($i['why'])<span>{{ $i['why'] }}</span>@endif
            @foreach ($i['quotes'] as $q)<blockquote style="margin:.25rem 0;overflow-wrap:anywhere" dir="auto">{{ $q }}</blockquote>@endforeach</li>@endforeach
        @if ($read['none'])<li>لم يُوجد في النصّ: {{ implode('، ', $read['none']) }}</li>@endif
    </ul>
    @if ($read['partly'])<p class="sub">لم يُقرأ الملفُّ كلُّه، فقد يكون في باقيه غيرُ هذا.</p>@endif
    @endif
</div>
