{{-- LDS · رسومٌ توضيحيّة خطّيةٌ من مفردةٍ واحدة (الخيطُ وعُقدُه) — $kind: empty|clear|search|locked|broken|offline.
     أصليّةٌ مرسومةٌ هنا: لا أصلَ خارجيّاً ولا رخصة. --}}
@php $k = $kind ?? 'empty'; @endphp
<svg class="lds-art" viewBox="0 0 160 96" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
@switch($k)
    @case('clear')
        <path d="M8 76h34M118 76h34"/><path class="a" d="M42 76c16 0 14-44 38-44s22 44 38 44"/><circle class="s" cx="80" cy="32" r="17"/><path class="a" d="m72 32 6 6 11-12"/><circle class="h" cx="42" cy="76" r="5" stroke="none"/><circle class="h" cx="118" cy="76" r="5" stroke="none"/>
        @break
    @case('search')
        <path d="M14 30h40M14 48h28M14 66h36M118 30h28M126 48h20M116 66h30"/><circle class="s" cx="82" cy="44" r="24"/><circle class="a" cx="82" cy="44" r="24"/><path class="a" d="m99 62 17 18"/><circle class="h" cx="82" cy="44" r="5" stroke="none"/>
        @break
    @case('locked')
        <path d="M8 60h44M108 60h44"/><path class="a" d="M64 44V32a16 16 0 0 1 32 0v12"/><rect class="s" x="52" y="44" width="56" height="38" rx="9"/><path d="M80 66v7"/><circle class="h" cx="80" cy="60" r="5" stroke="none"/>
        @break
    @case('broken')
        <path class="a" d="M8 52h42c8 0 10-10 16-10"/><path class="a" d="M152 52h-42c-8 0-10 10-16 10"/><path d="m74 26 4 10M88 24l-3 11M74 80l3-10M88 78l-4-10"/><circle class="h" cx="66" cy="42" r="5.5" stroke="none"/><circle class="h" cx="94" cy="62" r="5.5" stroke="none"/>
        @break
    @case('offline')
        <path d="M34 40a66 66 0 0 1 92 0M50 56a43 43 0 0 1 60 0"/><path class="a" d="M66 72a20 20 0 0 1 28 0"/><path d="M30 14l100 72"/><circle class="h" cx="80" cy="86" r="5" stroke="none"/>
        @break
    @default
        <rect x="14" y="20" width="38" height="24" rx="7"/><rect x="108" y="52" width="38" height="24" rx="7"/><path class="a" d="M52 32h14c14 0 14 32 28 32h14"/><rect class="s" x="63" y="34" width="34" height="28" rx="8" stroke-dasharray="4 5"/><circle class="h" cx="52" cy="32" r="5" stroke="none"/><circle class="h" cx="108" cy="64" r="5" stroke="none"/>
@endswitch
</svg>
