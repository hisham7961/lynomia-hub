{{-- قائمةُ تجارب — يتوقّع $rows --}}
<ul class="tr-l">@foreach ($rows as $x)<li><span><a href="{{ route('marketing.experiment', $x['id']) }}">{{ $x['title'] }}</a><small>{{ $x['state_label'] }}، <bdi dir="ltr">{{ $x['starts_on'] }}</bdi> إلى <bdi dir="ltr">{{ $x['ends_on'] }}</bdi></small></span><b>{{ $x['reading']['label'] }}</b></li>@endforeach</ul>
