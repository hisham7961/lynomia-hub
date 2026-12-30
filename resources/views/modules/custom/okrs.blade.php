{{-- النتائج الرئيسية للهدف — يتوقع $row (الهدف). التقدّم محسوب لا مكتوب --}}
@php $okr = hub_okr_progress($row->id, true); @endphp
<section class="wq-aim"><header class="wq-h"><h3>النتائج الرئيسية (KR)</h3>@if (hub_can(auth()->user(), 'krs', 'a'))<a class="btn ghost sm" href="{{ route('m.create', ['krs', 'objectiveId' => $row->id]) }}">＋ نتيجة رئيسية</a>@endif</header>
    @if (! $okr)<p class="wq-nil">لا نتائج رئيسية بعد — هدفٌ بلا نتائج قابلة للقياس ليس OKR.</p>@else
    <p class="wq-count"><b>{{ $okr['pct'] === null ? '—' : $okr['pct'] . '٪' }}</b> متوسط موزون، {{ $okr['measured'] }} مقيسة من {{ $okr['count'] }}@if ($okr['pct'] !== null && (int) $row->progress !== $okr['pct'])، والرقم اليدوي في السجل {{ (int) $row->progress }}٪ يخالف المحسوب@endif</p>
    <ul class="wq-kr">@foreach ($okr['krs'] as $kr)<li><a href="{{ route('m.show', ['krs', $kr['id']]) }}">{{ $kr['title'] }}</a><small>{{ $kr['status'] ?: '—' }}@if ($kr['auto'])، <span title="القيمة تُحسب من مؤشر مرتبط">آلي</span>@endif</small>
        <div class="wq-run {{ $kr['pct'] === null ? 'unk' : '' }}" aria-hidden="true"><i style="--w:{{ min(100, max(0, (int) $kr['pct'])) }}%"></i></div>
        <p class="mono">{{ $kr['current'] !== null ? rtrim(rtrim(number_format((float) $kr['current'], 2), '0'), '.') : '—' }} {{ $kr['unit'] }}<span>{{ $kr['pct'] === null ? '—' : $kr['pct'] . '٪' }}</span><b>{{ $kr['target'] !== null ? rtrim(rtrim(number_format((float) $kr['target'], 2), '0'), '.') : '—' }}</b></p></li>@endforeach</ul>@endif</section>
