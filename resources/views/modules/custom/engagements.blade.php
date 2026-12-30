{{-- صفحةُ الارتباط: الربحيةُ من مصادرها، ومشاريعُه وعقودُه، وموعدُ تجديده —
     لا رقمَ ربحٍ يُكتب باليد. تتوقع $row (الارتباط). --}}
@php
    $egPl = \App\Support\Finance\Engagements::pl($row);
    $egProjects = \App\Models\Project::whereNull('deleted_at')->where('engagement_id', $row->id)
        ->orderBy('name')->get(['id', 'name', 'status', 'progress']);
    $egContracts = \App\Models\Contract::whereNull('deleted_at')
        ->where(fn ($q) => $q->where('engagement_id', $row->id)->orWhere('id', $row->contract_id))
        ->orderByDesc('date_start')->orderBy('id')->get(['id', 'title', 'status', 'value', 'date_end']);
    $egRenew = $row->renewal ? now()->startOfDay()->diffInDays($row->renewal, false) : null;
    $egSeesMoney = ! hub_masked('engagements', 'revenue');
@endphp

@if ($egSeesMoney)
@php
    $egT = fn ($v, $c) => \App\Support\Finance\Currency::text((float) $v, $c);
    // المبلغُ بلا اسم عملته (مكتوبٌ قربَه) بمنازل عملته هو، لا عملة الأساس
    $egN = fn ($v, $c = null) => \App\Support\Finance\Currency::format((float) $v, $c ?? $egPl['currency']);
    // القيمةُ التعاقديّةُ تُقارَن بالمفوتَر حين تتّحد عملتُهما فقط
    $egSame = $egPl['currency'] === $egPl['contractCurrency'];
    $egTop = max(1, $egSame ? $egPl['contract'] : 0, (float) $egPl['revenue'], (float) $egPl['cost']); $egW = fn ($v) => round(max(0, $v) / $egTop * 100);
    $egUnbilled = array_filter(array_map(fn ($b) => $b['extraUnbilled'], $egPl['byCurrency']), fn ($v) => $v > 0);
@endphp
<section class="wq-pl"><h3>ربحية الارتباط @if ($egPl['mixed'])<span class="bdg wn" title="مبالغُ بأكثرَ من عملة — كلُّ عملةٍ وحدَها بلا جمع">عملات مختلطة</span>@endif</h3>
    @if ($egPl['currency'] !== null)
    <div class="wq-net {{ $egPl['profit'] < 0 ? 'late' : '' }}"><b class="mono">{{ $egN($egPl['profit']) }}</b><span>{{ $egPl['currency'] }} ربحاً@if ($egPl['margin'] !== null)، هامش {{ $egPl['margin'] }}٪@endif</span></div>
    <ul class="wq-lanes3">
        @if ($egPl['contract'] > 0)<li><span>القيمة التعاقدية</span><i style="--w:{{ $egSame ? $egW($egPl['contract']) : 0 }}%"></i><b class="mono">{{ $egSame ? $egN($egPl['contract']) : $egT($egPl['contract'], $egPl['contractCurrency']) }}</b>@if ($egSame && $egPl['revenue'] < $egPl['contract'])<small>بقي {{ $egN($egPl['contract'] - $egPl['revenue']) }} غير مفوتَر</small>@endif</li>@endif
        <li><span>المفوتَر</span><i class="r" style="--w:{{ $egW($egPl['revenue']) }}%"></i><b class="mono">{{ $egN($egPl['revenue']) }}</b><small>حُصّل {{ $egN($egPl['collected']) }}</small></li>
        <li><span>التكلفة</span><i class="c" style="--w:{{ $egW($egPl['cost']) }}%"></i><b class="mono">{{ $egN($egPl['cost']) }}</b><small>ساعات وبنية ومشتريات، {{ number_format($egPl['hours'], 1) }} ساعة فريق</small></li>
    </ul>
    @else
    <p class="wq-say wn">المشاريعُ ومشترياتُها بأكثرَ من عملة ولا أسعارَ صرفٍ تكفي لتوحيدها، فلا ربحَ ولا هامشَ مجموعَين: كلُّ عملةٍ وحدَها.</p>
    <table class="mini"><thead><tr><th>العملة</th><th>المفوتَر</th><th>حُصّل</th><th>التكلفة</th><th>الفرق</th></tr></thead>
        @foreach ($egPl['byCurrency'] as $c => $b)<tr><td>{{ $c }}</td><td class="mono">{{ $egN($b['revenue'], $c) }}</td><td class="mono">{{ $egN($b['collected'], $c) }}</td><td class="mono">{{ $egN($b['cost'], $c) }}</td><td class="mono {{ $b['net'] < 0 ? 'txt-bad' : '' }}">{{ $egN($b['net'], $c) }}</td></tr>@endforeach
    </table>
    <p class="wq-nil">@if ($egPl['contract'] > 0)القيمة التعاقدية {{ $egT($egPl['contract'], $egPl['contractCurrency']) }}، و@endif{{ number_format($egPl['hours'], 1) }} ساعة فريق.</p>
    @endif
    @if ($egPl['converted'])<p class="wq-say">بعض مشاريعه محوَّلة إلى {{ \App\Support\Finance\Currency::base() }} بأسعار الصرف المسجَّلة.</p>@endif
    @if ($egUnbilled)<p class="wq-say wn">مشترياتٌ للعميل لم تُفوتر: <b class="mono">{{ implode(' و', array_map(fn ($c, $v) => $egT($v, $c), array_keys($egUnbilled), $egUnbilled)) }}</b></p>@endif
    <p class="wq-nil">محسوبةٌ من الفواتير والساعات والمشتريات، وداخليّةٌ لا تصل عميلاً.</p></section>
@endif
@if ($egRenew !== null && $row->status !== 'منتهٍ' && $row->status !== 'ملغى')
<section class="wq-ren {{ $egRenew < 0 ? 'late' : ($egRenew <= 30 ? 'soon' : '') }}"><b>{{ abs((int) $egRenew) }}</b><p>{{ $egRenew < 0 ? 'يوماً فاتت على التجديد' : 'يوماً حتى التجديد' }}<small class="mono">{{ $row->renewal->toDateString() }}</small></p></section>
@endif
<section class="wq-prj"><header class="wq-h"><h3>مشاريع الارتباط <small>{{ $egProjects->count() }}</small></h3>@if (hub_can(auth()->user(), 'projects', 'a'))<a class="btn ghost xs" href="{{ route('m.create', 'projects') }}">＋ مشروع</a>@endif</header>
    @if ($egProjects->isEmpty())<p class="wq-nil">لا مشاريع بعد — اربط المشروعَ من حقل «الارتباط» في نموذجه.</p>@else
    <ul>@foreach ($egProjects as $p)
        @php $egProg = hub_progress($p->id)['pct'] ?? null; @endphp
        <li><a href="{{ route('m.show', ['projects', $p->id]) }}">{{ $p->name }}</a><small>{{ $p->status ?: '—' }}</small><i class="{{ $egProg === null ? 'unk' : '' }}" style="--w:{{ (int) $egProg }}%"></i><b>{{ $egProg !== null ? (int) $egProg . '٪' : '—' }}</b></li>
    @endforeach</ul>@endif</section>
@if ($egContracts->isNotEmpty())
<section class="wq-prj"><header class="wq-h"><h3>عقود الارتباط <small>{{ $egContracts->count() }}</small></h3></header>
    <ul class="wq-leaves">@foreach ($egContracts as $c)<li><a href="{{ route('m.show', ['contracts', $c->id]) }}"><b>{{ \Illuminate\Support\Str::limit($c->title, 50) }}</b><small>{{ $c->status ?: '—' }}@if ($c->date_end)، ينتهي {{ substr((string) $c->date_end, 0, 10) }}@endif</small>@if ($c->value)<span class="mono">{{ number_format((float) $c->value, 2) }}</span>@endif</a></li>@endforeach</ul></section>
@endif
@if (trim((string) $row->client_note) !== '')
<blockquote class="wq-quo"><small>ما يُشارك مع العميل</small>{{ $row->client_note }}</blockquote>
@endif
