{{-- خطُّ المحطات: حالاتُ الوحدة على سكةٍ واحدة، وسماكةُ السكة عددُ ما عليها، والمحطةُ رابطٌ يصفّي القائمة.
     يتوقّع: $stations[] = {name, n, url, on, hue} · اختياري $title و$say و$actUrl/$actLabel. المنقّطُ لا شيء فيه. --}}
@php $stMax = max(1, collect($stations)->max('n')); @endphp
<nav class="stn" aria-label="{{ $title ?? 'السجلات حسب الحالة' }}">
    <header><b>{{ $title ?? 'أين تقف السجلات' }}</b>@isset($say)<span>{{ $say }}</span>@endisset
        @isset($actUrl)<a class="btn sm" href="{{ $actUrl }}">{{ $actLabel }}</a>@endisset</header>
    <ol>
        @foreach ($stations as $st)
            <li class="{{ 'h-' . $st['hue'] }} {{ $st['n'] ? '' : 'nil' }} {{ $st['on'] ? 'on' : '' }}" style="--tk:{{ round(4 + 18 * sqrt($st['n'] / $stMax), 1) }}px">
                <a href="{{ $st['url'] }}" @if ($st['on']) aria-current="true" @endif><i>{{ number_format($st['n']) }}</i><em>{{ $st['name'] }}</em></a>
            </li>
        @endforeach
    </ol>
</nav>
