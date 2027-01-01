{{-- التحليلُ بمواضعه، وكلُّ بندٍ بمقام دليله. يتوقع $analysis، و$tools عنوانُ التحرير لمن يحرّر أو null --}}
@php use App\Support\Insights\Strategy\PlanDesk; use App\Support\Insights\Decisions\Evidence; @endphp
@foreach ($analysis['groups'] as $kind => $places)
@continue($kind !== 'swot' && ! array_filter($places))
@if ($kind !== 'swot')<h4 class="dfr-h4">{{ PlanDesk::KINDS[$kind] }}</h4>@endif
<div class="wq-ws {{ $kind === 'swot' ? 'two' : '' }}">@foreach ($places as $place => $items)
    @continue($kind !== 'swot' && ! $items)
    <section class="wq-box"><h4>{{ PlanDesk::PLACES[$kind][$place] }}</h4><div class="wq-proof">
    @if (! $items)<p class="wq-nil">لم يُكتب شيء.</p>@else<div>@foreach ($items as $x)<article>
        <p>{{ $x['text'] }}</p><small>{{ $x['label'] }}. {{ $x['because'] }}@if ($x['by_ai']) اقترحه الذكاء وقبله إنسان.@endif{{ $x['evidence']['withheld'] ? ' وله دليلٌ لا يظهر لحسابك.' : '' }}</small>
        @foreach ($x['evidence']['rows'] as $e)<small>{{ Evidence::ROLES[$e['role']] }}: @if ($e['link'])<a href="{{ $e['link'] }}">{{ $e['label'] }}</a>@elseif ($e['url'])<a href="{{ $e['url'] }}" target="_blank" rel="noopener noreferrer">{{ parse_url($e['url'], PHP_URL_HOST) }}</a>@else{{ $e['statement'] }} ({{ Evidence::KINDS[$e['kind']] }})@endif{{ $e['stale'] ? '، ' . $e['stale'] : '' }}</small>@endforeach
        @if ($tools)@include('strategy._point_tools', ['x' => $x, 'post' => $tools])@endif
    </article>@endforeach</div>@endif
    </div></section>@endforeach</div>
@endforeach
