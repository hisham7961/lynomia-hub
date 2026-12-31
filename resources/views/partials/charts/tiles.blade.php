{{-- كلٌّ مقسومٌ بلاطاً بقدر أجزائه (`Charts\Tiles`). $c · $question · $cur · $money · $url(رابطُ السطر أو null)، والقائمةُ التي فوقه جدولُه --}}
<section class="sl-why" aria-labelledby="ch-tiles"><h3 id="ch-tiles">{{ $question }}</h3>
    <p class="sub">مساحةُ كلِّ حسابٍ بقدر مبلغه من مجموعٍ قدرُه <bdi dir="ltr">{{ $money($c['total']) }}</bdi> {{ $cur }}.</p>
    <ul class="ch-tiles" data-roam aria-label="{{ $question }}">@foreach ($c['tiles'] as $t)
        @php $u = $t['rest'] ? null : $url($t['open']); $say = $t['label'] . ': ' . $money($t['value']) . ' ' . $cur . '، ' . $t['share'] . '٪'; $a = $t['wide']; $b = $t['slim']; @endphp
        <li class="{{ $t['rest'] ? 'rest' : 's' . $t['step'] }} {{ 'w-' . $a['room'] . ' m-' . $t['between'] . ' n-' . $b['room'] }}" style="--x:{{ $a['x'] }}%;--y:{{ $a['y'] }}%;--w:{{ $a['w'] }}%;--h:{{ $a['h'] }}%;--nx:{{ $b['x'] }}%;--ny:{{ $b['y'] }}%;--nw:{{ $b['w'] }}%;--nh:{{ $b['h'] }}%">
            @if ($u)<a href="{{ $u }}" aria-label="{{ $say }}" data-say="{{ $say }}">@else<span tabindex="0" role="img" aria-label="{{ $say }}" data-say="{{ $say }}">@endif<b>{{ $t['label'] }}</b><em>{{ str_replace(' ', "\u{00A0}", $t['short']) }} <small>{{ str_replace(' ', "\u{00A0}", $t['share']) }}٪</small></em>@if ($u)</a>@else</span>@endif</li>@endforeach</ul>
    <p class="ch-read" data-read aria-hidden="true">مُرَّ على مربّعٍ لترى مبلغَه.</p>
    @if ($c['left'])<p class="sl-note">بلا مساحةٍ لأن ما رُدّ فيها أكثرُ ممّا صُرف: @foreach ($c['left'] as $x){{ $x['label'] }} (<bdi dir="ltr">{{ $money($x['value']) }}</bdi>)@if (! $loop->last)، @endif @endforeach.</p>@endif
</section>
