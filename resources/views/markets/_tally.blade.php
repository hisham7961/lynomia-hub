{{-- كم لا نعرف وكم نفترض وكم نعرف، بهذا الترتيب. يتوقع $n و$said --}}
<div class="pe-flow" role="img" aria-label="{{ $said }}">@foreach (['unknown' => ['h-graphite', 'لا نعرفه'], 'assumed' => ['h-amber', 'نفترضه'], 'known' => ['h-teal', 'نعرفه']] as $k => [$hue, $name])@if ($n[$k])<span class="{{ $hue }}" style="--n:{{ $n[$k] }}"><b>{{ $n[$k] }}</b> {{ $name }}</span>@endif @endforeach</div>
