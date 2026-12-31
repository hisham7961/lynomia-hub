{{-- الأرقامُ خلف الجواب: `$sets` من `AskFigures::shape`. والقيمةُ تغيب في الجواب المحفوظ --}}
@if ($links = array_filter($sets, fn ($s) => isset($s['title'])))<p class="aq-fig">@foreach ($links as $l)<a class="btn sm" href="{{ $l['url'] }}">{{ $l['title'] }}</a> @endforeach</p>@endif
@foreach ($sets as $set) @continue(isset($set['title']))
{{-- العمرُ مرّةً إن اتّفقت الأرقام، وإلّا مع كلِّ رقم --}}
@php($same = count(array_unique(array_column($set['items'], 'as_of_text'))) === 1)
<div class="aq-fig">
    <dl>@foreach ($set['items'] as $m)
        <div><dt>{{ $m['label'] }}</dt><dd>@if ($m['value'] !== null)<b><bdi dir="ltr">{{ \App\Support\Money\Money::group($m['value'], str_starts_with($m['value'], '-')) }}{{ $m['unit'] === 'percent' ? '%' : '' }}</bdi></b>{{ $m['currency'] ? ' ' . \App\Support\Money\CurrencyCode::label($m['currency']) : '' }}، @endif
            <small>@if ($m['from'])من <bdi>{{ $m['from'] }}</bdi> إلى <bdi>{{ $m['to'] }}</bdi>. @endif{{ $same ? $m['definition'] : rtrim($m['definition'], ' .') . '.' }}@if (! $same) @include('ask._age')@endif</small></dd></div>
    @endforeach</dl>
    @if ($same)<p class="tk-hint">@include('ask._age', ['m' => $set['items'][0]])</p>@endif
    <p><a class="btn sm" href="{{ $set['url'] }}">{{ $set['url'] === route('portal.me') ? 'افتح «صندوقي»' : 'افتح الأرقام ومستنداتها' }}</a>
        @if ($set['can_follow_up'])<a class="btn ghost sm" href="{{ $set['url'] }}#followup">تابِعها بمهمّة</a>@endif</p>
</div>
@endforeach
