{{-- كلُّ ما كُتب في النسخة، بحقوله. يتوقع $v و$whole --}}
@if (str_contains(json_encode($whole, JSON_UNESCAPED_UNICODE), '•••') || str_contains(json_encode($whole, JSON_UNESCAPED_UNICODE), 'لا يظهر لحسابك'))<p class="wq-say wn">في هذه النسخة ما لا يظهر لحسابك.</p>@endif
@foreach ($whole as $title => $rows)<h4 class="dfr-h4">{{ $title }}</h4>
<div class="wq-proof">@foreach ($rows as $x)<article><b>{{ $x['name'] }}</b>@foreach ($x['fields'] as $f)<p>{{ $f['label'] }}: @if (str_contains($f['text'], "\n"))<br>@endif{!! nl2br(e($f['text'])) !!}</p>@endforeach</article>@endforeach</div>@endforeach
@if (! $whole)<p class="wq-nil">لا أهدافَ فيها ولا مبادرات.</p>@endif
