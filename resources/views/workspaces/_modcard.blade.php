{{-- بطاقةُ وحدةٍ في صفحة المساحة — مكتبٌ في جناحه:
     عدّاد + جديدُ الأسبوع + شارةُ الانتباه (wsatt). تُستدعى من كلِّ قسمٍ ومن «أخرى». --}}
@php $def = hub_mod($mk); $look = hub_mod_look($mk); $c = $cards[$mk] ?? null; $att = (int) ($attention[$mk] ?? 0); @endphp
<a href="{{ route('m.index', $mk) }}" class="ws-desk {{ 'h-' . ($look['hue']) }} {{ ($c['count'] ?? 0) ? '' : 'idle' }}">
    {{-- شارة الانتباه: يستحق أو تأخّر — تقول أين يُنظر --}}
    @if ($att)<span class="nbdg wsatt" title="{{ $att }} يحتاج انتباهاً">{{ $att }}<span class="vh"> يحتاج انتباهاً</span></span>@endif
    <i aria-hidden="true">{{ $look['icon'] }}</i>
    <b>{{ number_format($c['count'] ?? 0) }}</b>
    <span>{{ $def['label'] }}</span>
    @if (($c['week'] ?? 0) > 0)<small>+{{ $c['week'] }} هذا الأسبوع</small>@endif
</a>
