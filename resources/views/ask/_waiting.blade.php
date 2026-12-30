{{-- «ماذا ينتظرني؟» من `WithoutAModel`: كلُّ عنصرٍ برابطه، والأعجلُ أوّلاً --}}
<p class="aq-lead">{{ $w['lead'] }}</p>
@if ($w['items'] !== [])
    <ul class="aq-wait">
    @foreach ($w['items'] as $i)
        <li class="b{{ $i['bucket'] }}"><a href="{{ $i['url'] }}">{{ $i['title'] ?? $i['label'] }}</a>
            <small>{{ $i['title'] === null ? '' : $i['label'] }}{{ $i['title'] !== null && $i['when'] !== '' ? '، ' : '' }}{{ $i['when'] }}</small></li>
    @endforeach
    </ul>
@endif
<p><a class="btn sm" href="{{ route('portal.me') }}">{{ $w['more'] > 0 ? 'افتح «صندوقي» وفيه ' . \App\Support\Platform\Counted::of($w['more'], 'matter') . ' غيرُها' : 'افتح «صندوقي»' }}</a></p>
