{{-- خلف شاشات الدخول: خطوطُ العمل بألوانها، كلُّ خطٍّ مجالٌ ومحطاتُه تلتقي بغيرها --}}
<svg class="lds-thread" viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice" fill="none" stroke-width="13" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @foreach ([
        ['teal', 'M-40 170h330q60 0 60 60v340q0 60 60 60h1100'],
        ['violet', 'M-40 196h304q60 0 60 60v340q0 60 60 60h700q60 0 60-60V-40'],
        ['amber', 'M-40 760h560q60 0 60-60V-40'],
        ['azure', 'M1480 230h-240q-60 0-60 60v230q0 60-60 60H606q-60 0-60 60v300'],
        ['coral', 'M1480 760h-250q-60 0-60-60V300q0-60-60-60H-40'],
    ] as [$hue, $d])<path class="{{ 'h-' . $hue }}" style="stroke:var(--h)" d="{{ $d }}"/>@endforeach
    <g class="st">@foreach ([[120, 183, 1], [120, 760, 0], [337, 420, 1], [580, 120, 0], [1174, 420, 0], [860, 643, 1], [1144, 90, 0], [1350, 230, 0], [1330, 760, 0], [560, 830, 0], [180, 240, 0], [420, 760, 0]] as [$x, $y, $w])<rect x="{{ $x - ($w ? 24 : 13) }}" y="{{ $y - ($w ? 24 : 13) }}" width="{{ $w ? 48 : 26 }}" height="{{ $w ? 48 : 26 }}" rx="{{ $w ? 24 : 13 }}"/>@endforeach</g>
    <circle class="now" cx="1144" cy="330" r="17"/>
</svg>
