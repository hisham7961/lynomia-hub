{{-- خطواتٌ من رقمٍ إلى رقم (`Charts\Walk`). كلُّ صفٍّ اسمُه وعمودُه ومبلغُه مكتوباً، فالقائمةُ هي البديلُ المقروء. $c الرسم · $cur · $company · $money --}}
@include('partials.charts._hatch')
@php $at = \App\Support\Reports\Charts\Walk::place($c['steps']); $hid = 'ch-' . $c['key']; $end = null; @endphp
<section class="sl-why ch-walk" aria-labelledby="{{ $hid }}"><h3 id="{{ $hid }}">{{ $c['question'] }}</h3>
    <ol>@foreach ($c['steps'] as $i => $s)
        @php $b = $at['bars'][$i]; $from = $end; $end = $b['end'] ?? $end; $u = \App\Support\Insights\Books\BooksScreen::linesUrl($company, $s['open']); @endphp
        <li class="k-{{ $s['kind'] }}"><span class="who">@if ($u)<a href="{{ $u }}">{{ $s['label'] }}</a>@else{{ $s['label'] }}@endif @if ($s['note'])<small>{{ $s['note'] }}</small>@endif</span>
            <svg aria-hidden="true" focusable="false">@if ($at['zero'] !== '0.000')<line class="zero" x1="{{ $at['zero'] }}%" x2="{{ $at['zero'] }}%" y1="0" y2="100%"/>@endif
                @if ($s['kind'] !== 'total' && $from !== null)<line class="tie" x1="{{ $from }}%" x2="{{ $from }}%" y1="0" y2="{{ $b === null ? '100%' : '20%' }}"/>@endif
                @if ($b === null)<line class="unknown" x1="0" x2="100%" y1="50%" y2="50%"/>@else<rect x="{{ $b['x'] }}%" y="20%" width="{{ $b['w'] }}%" height="60%" rx="3" @if ($s['kind'] === 'gap') fill="url(#ch-hatch)"@endif/>@endif</svg>
            <span class="val">@if ($s['value'] === null)<span class="nil">غيرُ معلوم</span>@else<bdi dir="ltr">{{ $money($s['value'], $s['kind'] !== 'total') }}</bdi>@endif</span></li>
    @endforeach</ol>
    <p class="ch-say {{ $c['verdict']['agrees'] ? '' : 'bad' }}"><span aria-hidden="true">{{ $c['verdict']['agrees'] ? '✓' : '!' }}</span> {{ $c['verdict']['text'] }} <small>المبالغُ بـ{{ $cur }}</small></p>
</section>
