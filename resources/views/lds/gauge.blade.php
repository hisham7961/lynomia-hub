{{-- LDS · مقياسُ وضعيّة: $value (٠–١٠٠)، $label. اللونُ حكمٌ لا زينة: دون ٥٠ أحمر، دون ٨٠ زعفرانيّ. --}}
@php $gv = max(0, min(100, (int) $value)); $gl = 141.4; @endphp
<div class="lds-gauge" style="--g:var({{ $gv < 50 ? '--bad' : ($gv < 80 ? '--hot' : '--ok') }})" role="img" aria-label="{{ $label }}: {{ $gv }} من 100">
    <svg viewBox="0 0 110 66" fill="none" stroke-width="9" stroke-linecap="round" aria-hidden="true">
        <path class="trk" d="M10 58a45 45 0 0 1 90 0"/>
        <path class="val" d="M10 58a45 45 0 0 1 90 0" stroke-dasharray="{{ $gl }}" stroke-dashoffset="{{ round($gl * (1 - $gv / 100), 1) }}"/>
    </svg>
    <b aria-hidden="true">{{ $gv }}</b><span aria-hidden="true">{{ $label }}</span>
</div>
