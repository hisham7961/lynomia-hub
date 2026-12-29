{{-- LDS · خيطُ العُقد خلف شاشات الدخول --}}
<svg class="lds-thread" viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
    <path d="M-20 700h220c90 0 90-190 180-190h140c80 0 80 240 170 240h220c100 0 90-330 190-330h360"/>
    <path d="M-20 240h330c80 0 70 130 150 130h500c90 0 90-210 180-210h320"/>
    <path d="M200 700c0 90 70 120 150 120h420M960 370c0-120 60-250 160-250"/>
    @foreach ([[200, 700], [380, 510], [690, 750], [1100, 420], [310, 240], [960, 370], [1140, 160], [770, 820]] as $i => [$x, $y])<circle cx="{{ $x }}" cy="{{ $y }}" r="7" fill="#0B1F1B"/>@if (in_array($i, [1, 5], true))<circle class="h" cx="{{ $x }}" cy="{{ $y }}" r="6" stroke="none"/>@endif @endforeach
</svg>
