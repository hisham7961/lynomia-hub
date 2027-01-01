{{-- ودجة: مؤشرٌ من تقرير (`MetricTile`). $data = null لمن لا يفتح التقرير: لا اسمَ ولا رقم --}}
@if ($data === null)
<div class="card rc-tile"><p class="sub">مؤشرٌ لا يفتح لحسابك.</p></div>
@else
@php $h = $data['headline']; $n = fn (?string $v, bool $s = false) => $h['type'] === 'count' ? (string) $v : \App\Support\Money\Money::group($v, $s); @endphp
<a class="card rc-tile" href="{{ $data['url'] }}"><b>{{ $data['title'] }}</b><small>{{ $data['company'] }}</small><small class="when">{{ $data['when'] }}</small>
    @if ($h === null || $h['value'] === null)<p class="sub">غيرُ متاح: {{ $data['reason'] }}</p>
    @else<p class="sl-fig">@if ($h['type'] === 'money')@card($h['value'], $data['currency'])@else<bdi dir="ltr">{{ $n($h['value']) }}{{ $h['type'] === 'percent' ? '%' : '' }}</bdi>@endif</p>
    @if ($h['label'] !== $data['title'])<small>{{ $h['label'] }}</small>@endif
    @if ($h['previous'] !== null)<small>@include('partials.change', ['dir' => $h['direction'], 'delta' => $n($h['delta'], true)])، وكان <bdi dir="ltr">{{ $n($h['previous']) }}</bdi></small><small class="rc-ag">@include('reportcenter._against', ['against' => $data['against']])</small>@elseif ($data['comparison_reason'])<small>بلا مقارنة: {{ $data['comparison_reason'] }}</small>@endif
    @unless ($data['complete'])<small class="bad">المصدرُ لم يكتمل لهذه الفترة</small>@endunless @endif</a>
@endif
