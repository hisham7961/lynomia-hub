{{-- نهرُ المال (`Charts\River`): السُمكُ بقدر المبلغ، والأسماءُ والمبالغُ نصٌّ على الجانبين. والقائمةُ تحته جدولُه. $c · $cur · $company · $money --}}
@php $r = \App\Support\Reports\Charts\River::draw($c['sources'], $c['branches']); @endphp
@if ($r)
@include('partials.charts._hatch')
<section class="sl-why" aria-labelledby="ch-river"><h3 id="ch-river">{{ $c['question'] }}</h3>
    <div class="ch-water" style="--h:{{ $r['height'] }}px">
        @foreach (['sources' => 'من أين جاء', 'branches' => 'أين ذهب'] as $side => $name)
        <ul class="{{ $side }}" aria-label="{{ $name }}">@foreach ($r[$side] as $x)
            @php $u = \App\Support\Insights\Books\BooksScreen::linesUrl($company, $x['open']); @endphp
            <li class="{{ 'k-' . $x['kind'] }}" style="--y:{{ $x['mid'] }}px">@if ($u)<a href="{{ $u }}">{{ $x['label'] }}</a>@else<span>{{ $x['label'] }}</span>@endif<b>@if ($x['value'] === null)غيرُ معلوم@else<bdi dir="ltr">{{ $money($x['value']) }}</bdi>@endif</b></li>
        @endforeach</ul>
        @endforeach
        <svg viewBox="0 0 100 {{ $r['height'] }}" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            @foreach ([...$r['sources'], ...$r['branches']] as $x)<path class="{{ 'k-' . $x['kind'] }}" d="{{ $x['d'] }}" @if ($x['kind'] === 'loss') fill="url(#ch-hatch)"@endif/>@endforeach
            <rect class="trunk" x="37.8" y="{{ $r['trunk']['y'] }}" width="14.4" height="{{ $r['trunk']['h'] }}"/></svg>
    </div>
    <p class="ch-say {{ $c['verdict']['agrees'] ? '' : 'bad' }}"><span aria-hidden="true">{{ $c['verdict']['agrees'] ? '✓' : '!' }}</span> {{ $c['verdict']['text'] }} <small>المبالغُ بـ{{ $cur }}، والمجموع <bdi dir="ltr">{{ $money($c['total']) }}</bdi></small></p>
</section>
@endif
