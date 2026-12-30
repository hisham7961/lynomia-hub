{{-- (WP-2.7) النبضُ من دلاء http_metric_buckets المجمَّعة (لا صفوفَ زيارات تُجلب
     للعدّ) — وبلا حركةٍ مقيسةٍ بعدُ يقولها بصدق بدل رسمِ أعمدةٍ صفرية موهِمة. --}}
@php $pulseMeasured = collect($pulse)->contains(fn ($p) => $p['hits'] > 0 || $p['errs'] > 0); @endphp
<div class="tc-pulse">
    <h3>نبض ٢٤ ساعة <small>طلبات HTTP لكل ساعة، والساعة ذات الأخطاء مقطوعة الرأس بلونٍ آخر</small></h3>
    @if (! $pulseMeasured)
        @include('partials.empty', ['text' => 'لا حركةَ مقيسةً خلال ٢٤ ساعة — سيبدأ القياس من الآن', 'icon' => '📈'])
    @else
        <ol dir="ltr">@foreach ($pulse as $p)<li class="{{ $p['errs'] ? 'err' : ($p['hits'] ? '' : 'nil') }}" style="--l:{{ max(2, $p['pct']) }}%" title="الساعة {{ $p['hour'] }}:00 — {{ $p['hits'] }} طلباً{{ $p['errs'] ? '، ' . $p['errs'] . ' خطأ' : '' }}"><i></i>@if ($loop->index % 4 === 0 || $loop->last)<small>{{ $loop->last ? 'الآن' : $p['hour'] . ':00' }}</small>@endif</li>@endforeach</ol>
    @endif
</div>
