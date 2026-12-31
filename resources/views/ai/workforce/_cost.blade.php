{{-- كلفةُ الشهر على سقفه. المتغيّر: $m (Money::of) --}}
@php $pc = $m['cap'] === null ? null : \Brick\Math\BigDecimal::of($m['month'])->multipliedBy(100)->dividedBy($m['cap'], 0, \Brick\Math\RoundingMode::HALF_UP)->toInt(); @endphp
<div class="wf-cost">@php($none = $m['month_unknown'] > 0 && (float) $m['month'] == 0.0)<b>{{ $none ? 'غير معلومة' : \App\Support\Ai\Workforce\Money::say($m['month']) }}</b><small>@if ($m['month_unknown']){{ $none ? '' : 'على الأقل، ومعها ' }}{{ \App\Support\Platform\Counted::of($m['month_unknown'], 'call') }} بكلفة غير معلومة @endifهذا الشهر@if ($m['cap'] !== null) من سقف {{ \App\Support\Ai\Workforce\Money::say($m['cap']) }}@endif</small>
    @if ($pc !== null)<i aria-hidden="true" style="--w:{{ min(100, $pc) }}%"></i>@endif
</div>
