{{-- LDS · خطُّ مراحلَ موصول. $steps[] = {label, sub?, state: done|now|bad|todo} --}}
<ol class="lds-path">
    @foreach ($steps as $s)
        <li class="{{ $s['state'] ?? 'todo' }}" @if (($s['state'] ?? '') === 'now') aria-current="step" @endif><b>{{ $s['label'] }}</b>@if (! empty($s['sub']))<small>{{ $s['sub'] }}</small>@endif</li>
    @endforeach
</ol>
