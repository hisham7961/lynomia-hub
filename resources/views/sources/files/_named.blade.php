<li><a href="{{ route('sources.files.show', $id) }}"><bdi>{{ $one['name'] }}</bdi></a>@if ($one['at'])، أُدخل <bdi dir="ltr">{{ $one['at']->format('Y-m-d H:i') }}</bdi>@endif</li>
