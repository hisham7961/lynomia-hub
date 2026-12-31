@use('App\Support\Platform\Modules\FieldMask')
{{-- صفحةُ الارتباط: الربحيةُ من مصادرها، ومشاريعُه وعقودُه، وموعدُ تجديده —
     لا رقمَ ربحٍ يُكتب باليد. تتوقع $row (الارتباط). --}}
@php
    $egU = auth()->user(); $egHid = FieldMask::TEXT;
    // وكلُّ رقمٍ من حقوله: المفوتَرُ من المستندات، والتكلفةُ من مصادرها، والربحُ من طرفَيه
    $egS = \App\Support\Finance\Engagements::sees(); $egPl = \App\Support\Finance\Engagements::pl($full, $egS);
    // المشاريعُ والعقودُ لمن يملك وحدتَيهما وفي نطاقه، والرابطُ المحجوبُ لا يُسرَد به
    $egSeesProjects = hub_can($egU, 'projects', 'v') && ! FieldMask::hidden('projects', 'engagementId');
    $egProjects = ! $egSeesProjects ? collect() : FieldMask::rows('projects', hub_scope(\App\Models\Project::query(), 'projects')
        ->whereNull('deleted_at')->where('engagement_id', $row->id)
        ->orderBy('name')->orderBy('id')->get(['id', 'name', 'status', 'progress']));
    $egContracts = ! hub_can($egU, 'contracts', 'v') ? collect() : FieldMask::rows('contracts', hub_scope(\App\Models\Contract::query(), 'contracts')
        ->whereNull('deleted_at')
        ->where(fn ($q) => $q->when(! FieldMask::hidden('contracts', 'engagementId'), fn ($w) => $w->where('engagement_id', $row->id))->orWhere('id', $row->contract_id ?: '-'))
        ->when(! FieldMask::hidden('contracts', 'start'), fn ($q) => $q->orderByDesc('date_start'))
        ->orderBy('id')->get(['id', 'title', 'status', 'value', 'currency', 'date_end']));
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
    $egIf = fn (string $k, $v, $c = null) => $egS[$k] ? $egT($v, $c) : $egHid;
    $egIn = fn (string $k, $v, $c = null) => $egS[$k] ? $egN($v, $c) : $egHid;
    $egTop = max(1, $egSame && $egS['contract'] ? $egPl['contract'] : 0, $egS['revenue'] ? (float) $egPl['revenue'] : 0, $egS['cost'] ? (float) $egPl['cost'] : 0);
    $egW = fn (string $k, $v) => $egS[$k] ? round(max(0, $v) / $egTop * 100) : 0;
    $egUnbilled = array_filter(array_map(fn ($b) => $b['extraUnbilled'], $egPl['byCurrency']), fn ($v) => $v > 0);
    $egHours = $egS['logged'] ? number_format($egPl['hours'], 1) . ' ساعة فريق' : 'ساعات الفريق ' . $egHid;
@endphp
<section class="wq-pl"><h3>ربحية الارتباط @if ($egPl['mixed'])<span class="bdg wn" title="مبالغُ بأكثرَ من عملة — كلُّ عملةٍ وحدَها بلا جمع">عملات مختلطة</span>@endif</h3>
    @if ($egPl['currency'] !== null)
    <div class="wq-net {{ $egS['profit'] && $egPl['profit'] < 0 ? 'late' : '' }}">@if ($egS['profit'])<b class="mono">{{ $egN($egPl['profit']) }}</b><span>{{ $egPl['currency'] }} ربحاً@if ($egPl['margin'] !== null)، هامش {{ $egPl['margin'] }}٪@endif</span>@else<b>{{ $egHid }}</b><span>الربح والهامش</span>@endif</div>
    <ul class="wq-lanes3">
        @if ($egPl['contract'] > 0)<li><span>القيمة التعاقدية</span><i style="--w:{{ $egSame ? $egW('contract', $egPl['contract']) : 0 }}%"></i><b class="mono">{{ $egSame ? $egIn('contract', $egPl['contract']) : $egIf('contract', $egPl['contract'], $egPl['contractCurrency']) }}</b>@if ($egSame && $egS['contract'] && $egS['revenue'] && $egPl['revenue'] < $egPl['contract'])<small>بقي {{ $egN($egPl['contract'] - $egPl['revenue']) }} غير مفوتَر</small>@endif</li>@endif
        <li><span>المفوتَر</span><i class="r" style="--w:{{ $egW('revenue', $egPl['revenue']) }}%"></i><b class="mono">{{ $egIn('revenue', $egPl['revenue']) }}</b><small>حُصّل {{ $egIn('collected', $egPl['collected']) }}</small></li>
        <li><span>التكلفة</span><i class="c" style="--w:{{ $egW('cost', $egPl['cost']) }}%"></i><b class="mono">{{ $egIn('cost', $egPl['cost']) }}</b><small>ساعات وبنية ومشتريات، {{ $egHours }}</small></li>
    </ul>
    @else
    <p class="wq-say wn">المشاريعُ ومشترياتُها بأكثرَ من عملة ولا أسعارَ صرفٍ تكفي لتوحيدها، فلا ربحَ ولا هامشَ مجموعَين: كلُّ عملةٍ وحدَها.</p>
    <table class="mini"><thead><tr><th>العملة</th><th>المفوتَر</th><th>حُصّل</th><th>التكلفة</th><th>الفرق</th></tr></thead>
        @foreach ($egPl['byCurrency'] as $c => $b)<tr><td>{{ $c }}</td><td class="mono">{{ $egIn('revenue', $b['revenue'], $c) }}</td><td class="mono">{{ $egIn('collected', $b['collected'], $c) }}</td><td class="mono">{{ $egIn('cost', $b['cost'], $c) }}</td><td class="mono {{ $egS['profit'] && $b['net'] < 0 ? 'txt-bad' : '' }}">{{ $egIn('profit', $b['net'], $c) }}</td></tr>@endforeach
    </table>
    <p class="wq-nil">@if ($egPl['contract'] > 0)القيمة التعاقدية {{ $egIf('contract', $egPl['contract'], $egPl['contractCurrency']) }}، و@endif{{ $egHours }}.</p>
    @endif
    @if ($egPl['converted'])<p class="wq-say">بعض مشاريعه محوَّلة إلى {{ \App\Support\Finance\Currency::base() }} بأسعار الصرف المسجَّلة.</p>@endif
    @if ($egUnbilled)<p class="wq-say wn">مشترياتٌ للعميل لم تُفوتر: <b class="mono">{{ implode(' و', array_map(fn ($c, $v) => $egT($v, $c), array_keys($egUnbilled), $egUnbilled)) }}</b></p>@endif
    <p class="wq-nil">محسوبةٌ من الفواتير والساعات والمشتريات، وداخليّةٌ لا تصل عميلاً.</p></section>
@endif
@if ($egRenew !== null && $row->status !== 'منتهٍ' && $row->status !== 'ملغى')
<section class="wq-ren {{ $egRenew < 0 ? 'late' : ($egRenew <= 30 ? 'soon' : '') }}"><b>{{ abs((int) $egRenew) }}</b><p>{{ $egRenew < 0 ? 'يوماً فاتت على التجديد' : 'يوماً حتى التجديد' }}<small class="mono">{{ $row->renewal->toDateString() }}</small></p></section>
@endif
@if ($egSeesProjects)
<section class="wq-prj"><header class="wq-h"><h3>مشاريع الارتباط <small>{{ $egProjects->count() }}</small></h3>@if (hub_can(auth()->user(), 'projects', 'a'))<a class="btn ghost xs" href="{{ route('m.create', 'projects') }}">＋ مشروع</a>@endif</header>
    @if ($egProjects->isEmpty())<p class="wq-nil">لا مشاريع بعد — اربط المشروعَ من حقل «الارتباط» في نموذجه.</p>@else
    <ul>@foreach ($egProjects as $p)
        @php $egProg = \App\Support\Insights\ProjectProgress::seen($p->id)['pct'] ?? null; @endphp
        <li><a href="{{ route('m.show', ['projects', $p->id]) }}">{{ $p->name }}</a><small>{{ FieldMask::text('projects', 'status', $p->status ?: '—') }}</small><i class="{{ $egProg === null ? 'unk' : '' }}" style="--w:{{ (int) $egProg }}%"></i><b>{{ \App\Support\Insights\ProjectProgress::text($egProg) }}</b></li>
    @endforeach</ul>@endif</section>
@endif
@if ($egContracts->isNotEmpty())
<section class="wq-prj"><header class="wq-h"><h3>عقود الارتباط <small>{{ $egContracts->count() }}</small></h3></header>
    <ul class="wq-leaves">@foreach ($egContracts as $c)<li><a href="{{ route('m.show', ['contracts', $c->id]) }}"><b>{{ \Illuminate\Support\Str::limit($c->title, 50) }}</b><small>{{ FieldMask::text('contracts', 'status', $c->status ?: '—') }}@if ($c->date_end)، ينتهي {{ substr((string) $c->date_end, 0, 10) }}@endif</small>@if (FieldMask::hidden('contracts', ['value', 'currency']))<span>القيمة {{ $egHid }}</span>@elseif ($c->value)<span class="mono">{{ number_format((float) $c->value, 2) }} {{ \App\Support\Finance\Currency::canon($c->currency) }}</span>@endif</a></li>@endforeach</ul></section>
@endif
@if (trim((string) $row->client_note) !== '')
<blockquote class="wq-quo"><small>ما يُشارك مع العميل</small>{{ $row->client_note }}</blockquote>
@endif
