{{-- الأرقامُ خلف الجواب: `$sets` من `AskFigures::shape`. والقيمةُ تغيب في الجواب المحفوظ --}}
@if ($links = array_filter($sets, fn ($s) => isset($s['title'])))<p class="aq-fig">@foreach ($links as $l)<a class="btn sm" href="{{ $l['url'] }}">{{ $l['title'] }}</a> @endforeach</p>@endif
@foreach ($sets as $set) @continue(isset($set['title']))
<div class="aq-fig">
    <dl>@foreach ($set['items'] as $m)
        <div><dt>{{ $m['label'] }}</dt><dd>@if ($m['value'] !== null)<b><bdi dir="ltr">{{ \App\Support\Money\Money::group($m['value'], str_starts_with($m['value'], '-')) }}{{ $m['unit'] === 'percent' ? '%' : '' }}</bdi></b>{{ $m['currency'] ? ' ' . \App\Support\Money\CurrencyCode::label($m['currency']) : '' }}، @endif
            <small>@if ($m['from'])من <bdi>{{ $m['from'] }}</bdi> إلى <bdi>{{ $m['to'] }}</bdi>. @endif{{ $m['definition'] }}</small></dd></div>
    @endforeach</dl>
    <p><a class="btn sm" href="{{ $set['url'] }}">افتح الأرقام ومستنداتها</a>
        @if ($set['can_follow_up'])<a class="btn ghost sm" href="{{ $set['url'] }}#followup">تابِعها بمهمّة</a>@endif</p>
</div>
@endforeach
