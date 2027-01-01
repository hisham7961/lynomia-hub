{{-- على صفحة القضية أو العقد أو الكيان: عند من أوراقُها --}}
@if ($a)<section class="sl-src"><h3>مستشارون من الخارج</h3>
    @if ($a['rows'])<ul class="lw-l">@foreach ($a['rows'] as $x)<li class="lw-f"><div><a href="{{ route('law.advisers.show', $x['id']) }}"><bdi>{{ $x['name'] }}</bdi></a><small>{{ $x['discipline'] }}</small></div><small>{{ $x['state'] }}، إلى <bdi>{{ $x['until'] }}</bdi></small></li>@endforeach</ul>@endif
    <p class="wq-do"><a class="btn" href="{{ $a['url'] }}">سلّم أوراقاً لمستشار</a></p></section>@endif
