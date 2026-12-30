{{-- كلفةُ الشهر على سقفه. المتغيّر: $m (Money::of) --}}
@php $pc = $m['cap'] === null ? null : \Brick\Math\BigDecimal::of($m['month'])->multipliedBy(100)->dividedBy($m['cap'], 0, \Brick\Math\RoundingMode::HALF_UP)->toInt(); @endphp
<div class="wf-cost"><b>{{ \App\Support\Ai\Workforce\Money::say($m['month']) }}</b><small>هذا الشهر@if ($m['cap'] !== null) من سقف {{ \App\Support\Ai\Workforce\Money::say($m['cap']) }}@endif</small>
    @if ($pc !== null)<i aria-hidden="true" style="--w:{{ min(100, $pc) }}%"></i>@endif
    @if ($m['unknown'])<small>{{ \App\Support\Platform\Counted::of($m['unknown'], 'call') }} بكلفة غير معلومة</small>@endif</div>
