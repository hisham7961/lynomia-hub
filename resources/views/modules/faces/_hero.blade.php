{{-- السجلُّ بشكله الذي عُرف به في قائمته، كبيراً: من فتح ورقةً وجد ورقة، ومن فتح سيرفراً وجد وحدتَه في الخزانة --}}
@php
    $F = \App\Support\Platform\Modules\Face::class; $face = $F::MAP[$module][0] ?? null;
    $xs = $face && ! hub_is_client(auth()->user()) ? $F::rows($module, $def, [$row], [])[0] : [];
    $canBulk = false; $trash = false; $bare = true;
@endphp
@if ($xs)<div class="face {{ in_array($face, $F::WIDE, true) ? 'hero-wide' : 'hero-obj' }}" data-face="{{ $face }}">@include('modules.faces.' . $face)</div>@endif
