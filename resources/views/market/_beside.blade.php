{{-- صنفُ منافسٍ بجانب صنفنا. يتوقع $r و$top (المبلغُ الذي عرضُه الشريطُ كلُّه) و$href --}}
@php
    use App\Support\Insights\Strategy\Market\RivalBook;
    $b = $r['beside'];
    $share = fn ($m) => $m === null || $top === null || $top->isZero() ? 0 : (int) (string) $m->amount->multipliedBy(100)->dividedBy($top->amount, 0, \Brick\Math\RoundingMode::HalfUp);
@endphp
<li class="{{ $b['ok'] ? (str_starts_with((string) $b['percent'], '-') ? 'dn' : 'up') : 'none' }}">
    <div class="who"><b><a href="{{ $href }}">{{ $r['name'] }}</a></b><small>{{ $r['rival'] }}{{ $r['size'] ? '، ' . $r['size'] : '' }}{{ $r['country'] ? '، ' . $r['country'] : '' }}@if ($r['price'])<br>رآه {{ $r['price']['by'] }} في <bdi>{{ $r['price']['seen_on'] }}</bdi>، <a href="{{ $r['price']['url'] }}" rel="noopener noreferrer nofollow" target="_blank">الرابط</a>@endif
        @foreach ($b['why'] as $w)<br><em>لا يُقارن:</em> {{ $w }}.@endforeach @foreach ($b['notes'] as $w)<br>{{ $w }}.@endforeach</small></div>
    <div class="track" aria-hidden="true">@if ($b['ok'])<i style="--w:{{ $share($b['theirs']) }}%"></i><s style="--w:{{ min(99, $share($b['ours'])) }}%"></s>@endif</div>
    <div class="val">@if ($b['ok'])<bdi>{{ RivalBook::money($b['theirs']) }}</bdi><small>{{ RivalBook::say((string) $b['percent']) }}</small>@if ($r['price']['money']->toString() !== $b['theirs']->toString())<small>المسجل <bdi>{{ RivalBook::money($r['price']['money']) }}</bdi></small>@endif
        @elseif ($r['price'])<bdi>{{ RivalBook::money($r['price']['money']) }}</bdi><small>{{ $r['price']['kind_label'] }}</small>@else<small>{{ $r['hidden'] ? 'محجوب' : 'بلا سعر' }}</small>@endif</div>
</li>
