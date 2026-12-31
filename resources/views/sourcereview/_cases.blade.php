<nav class="tabs sub" aria-label="حال ما لا يتفق">
    @foreach (\App\Support\Fabric\Reconcile\CaseDesk::SHOWS as $k => $n)<a class="tab {{ $k === $show ? 'on' : '' }}" @if ($k === $show) aria-current="true" @endif href="{{ $go(['tab' => $tab, 'show' => $k, 'kind' => $kind]) }}">{{ $n }}@if ($counts[$k] ?? 0) {{ $counts[$k] }}@endif</a>@endforeach
</nav>
@if (count($kinds) > 1)
<form method="GET" action="{{ route('sourcereview.index') }}" class="sl-ask" aria-label="تضييق الحالات">
    <input type="hidden" name="tab" value="{{ $tab }}"><input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="show" value="{{ $show }}">
    <label>ما الذي قورن <select class="inp" name="kind" data-submit-on-change><option value="">الكل</option>@foreach ($kinds as $k => $n)<option value="{{ $k }}" @selected($k === $kind)>{{ $n }}</option>@endforeach</select></label>
    <button class="btn">عرض</button>
</form>
@endif
@if ($rows->isEmpty())
    @include('partials.empty', ['text' => ['waiting' => 'لا فرق ينتظر قراراً. ما قورن اتفق طرفاه أو عُرف ما يفسّر الفرق.', 'unsure' => 'لا حالة ينقصها دليل.', 'explained' => 'لا فرق له تفسير معروف الآن.', 'closed' => 'لم تُغلق حالة بعد.'][$show]])
@else
<section class="sl-docs" aria-label="{{ \App\Support\Fabric\Reconcile\CaseDesk::SHOWS[$show] }}"><ol class="rv-cases">
    @foreach ($rows as $c)
    <li><div class="who"><a href="{{ route('sourcereview.case', $c['id']) }}"><bdi>{{ $c['title'] }}</bdi></a><small>{{ $c['kind_label'] }}، {{ $c['source'] }}، @if ($c['is_of_a_day']){{ \App\Support\Platform\Counted::of($c['counted'], 'order') }}@else<bdi dir="ltr">{{ $c['day'] }}</bdi>@endif</small></div>
        @include('sourcereview._sides', ['c' => $c])
        <div class="gap">@if ($c['gap_text'] !== null)<b><bdi>{{ $c['gap_text'] }}</bdi></b>@endif @if ($c['state'] === 'accepted' || $show === 'closed' || $c['reason'] !== 'discrepancy')<small>{{ $c['state'] === 'accepted' ? 'قبله ' . $c['accepted_by'] : ($show === 'closed' ? $c['state_label'] : $c['reason_label']) }}</small>@endif</div></li>
    @endforeach
</ol></section>
@include('partials.pagination', ['paginator' => $rows])
<p class="sub">{{ $show === 'closed' ? 'آخر ما أُغلق أولاً.' : 'الأكبر فرقاً أولاً في كل عملة.' }} ولا يُصحَّح رقم مصدر من هنا: القبول يقول إن الفرق معروف ومتروك.</p>
@endif
