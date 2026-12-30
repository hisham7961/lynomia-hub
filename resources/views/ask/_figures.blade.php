{{-- الأرقامُ خلف الجواب: `$sets` من `AskFigures::shape`. والقيمةُ تغيب في الجواب المحفوظ --}}
@foreach ($sets as $set)
<div class="aq-fig">
    <dl>@foreach ($set['items'] as $m)
        <div><dt>{{ $m['label'] }}</dt><dd>@if ($m['value'] !== null)<b><bdi dir="ltr">{{ \App\Support\Money\Money::group($m['value'], str_starts_with($m['value'], '-')) }}{{ $m['unit'] === 'percent' ? '%' : '' }}</bdi></b>{{ $m['currency'] ? ' ' . \App\Support\Money\CurrencyCode::label($m['currency']) : '' }}، @endif
            <small>@if ($m['from'])من <bdi>{{ $m['from'] }}</bdi> إلى <bdi>{{ $m['to'] }}</bdi>. @endif{{ $m['definition'] }}</small></dd></div>
    @endforeach</dl>
    <p><a class="btn sm" href="{{ $set['url'] }}">{{ $set['url'] === route('portal.me') ? 'افتح «صندوقي»' : 'افتح الأرقام ومستنداتها' }}</a>
        @if ($set['can_follow_up'])<a class="btn ghost sm" href="{{ $set['url'] }}#followup">تابِعها بمهمّة</a>@endif</p>
</div>
@endforeach
