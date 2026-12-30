{{-- رأسُ شاشات الدفاتر: العنوانُ والاختيار. --}}
@php $custom = $f['period'] === 'custom'; @endphp
<div class="lx-head" style="--mh:var(--teal)">
    <span class="lx-ico" aria-hidden="true">📒</span><div><h2>{{ $title }}</h2><p>{{ $sub }}</p></div>
    @isset($back)<div class="spacer"></div><a class="btn ghost sm" href="{{ $back }}">{{ $backLabel ?? 'دفاتر الشركة' }}</a>@endisset
</div>
@if ($companies && ($ask ?? true))
<form method="GET" action="{{ url()->current() }}" class="sl-ask" aria-label="اختيار الشركة والفترة">
    @foreach ($carry ?? [] as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $f['company'])>{{ $n }}</option>@endforeach</select></label>
    <label>الفترة <select class="inp" name="period" data-submit-on-change>@foreach (\App\Support\Insights\Sales\SalesScreen::PERIODS as $k => $n)<option value="{{ $k }}" @selected($k === $f['period'])>{{ $n }}</option>@endforeach</select></label>
    @if ($custom)
        <label>من <input class="inp" type="date" name="from" value="{{ $f['from'] }}" required></label>
        <label>إلى <input class="inp" type="date" name="to" value="{{ $f['to'] }}" required></label>
    @endif
    @if ($compare ?? true)<label>مقابل <select class="inp" name="compare" data-submit-on-change>@foreach (\App\Support\Metrics\DateRange::MODES as $k => $n)<option value="{{ $k }}" @selected($k === $f['compare'])>{{ $n }}</option>@endforeach</select></label>@endif
    <button class="btn">عرض الأرقام</button>
</form>
@if ($bad)<p class="sl-note bad" role="alert">تعذّرت قراءةُ الفترة: {{ $bad }}. المعروضُ الشهرُ حتى أمس؛ صحّح التاريخين وأعِد العرض.</p>@endif
@endif
