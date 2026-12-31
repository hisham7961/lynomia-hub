{{-- المفتوحُ من قضايا الكيان أو مراسلاته: $of من `CasePage::ofCompanies` أو `LetterPage::ofCompanies` --}}
@if ($of && $of['open'] + $of['closed'])
<section class="sl-src" id="{{ $module }}" aria-labelledby="lw-{{ $module }}"><h3 id="lw-{{ $module }}">{{ $title }}</h3>
    @if ($of['rows'])<ul class="lw-l">@foreach (array_slice($of['rows'], 0, 6) as $x)<li class="lw-f"><div><a href="{{ $x['url'] }}">{{ $x['title'] }}</a>@if ($x['about'])<small>{{ $x['about'] }}</small>@endif</div>@if ($x['status'])<small><span class="bdg {{ hub_tone($x['status']) }}">{{ $x['status'] }}</span></small>@endif</li>@endforeach</ul>@endif
    <p class="wq-nil">{{ $of['open'] ? '' : $none }}@if ($of['open'] > 6)والمفتوحةُ {{ \App\Support\Platform\Counted::of($of['open'], $one) }}. @endif @if ($of['closed']){{ $ended }} {{ \App\Support\Platform\Counted::of($of['closed'], $one) }}. @endif<a href="{{ route('m.index', $module) }}">{{ $all }}</a></p></section>
@endif
