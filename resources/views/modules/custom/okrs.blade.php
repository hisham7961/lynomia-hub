{{-- النتائج الرئيسية للهدف — يتوقع $row (الهدف). التقدّم محسوب لا مكتوب --}}
@use('App\Support\Platform\Modules\FieldMask')
@php
    $okr = hub_okr_progress($row->id, true);
    $okHid = $okr['hid'] ?? \App\Support\Insights\OkrCentre::hides();
    $okNum = fn ($key, $v) => FieldMask::hidden('krs', $key) ? 'محجوب' : ($v !== null ? rtrim(rtrim(number_format((float) $v, 2), '0'), '.') : '—');
@endphp
<section class="wq-aim"><header class="wq-h"><h3>النتائج الرئيسية (KR)</h3>@if (hub_can(auth()->user(), 'krs', 'a'))<a class="btn ghost sm" href="{{ route('m.create', ['krs', 'objectiveId' => $row->id]) }}">＋ نتيجة رئيسية</a>@endif</header>
    @if (! $okr)<p class="wq-nil">{{ $okHid['link'] ? FieldMask::TEXT : 'لا نتائج رئيسية بعد — هدفٌ بلا نتائج قابلة للقياس ليس OKR.' }}</p>@else
    <p class="wq-count"><b>{{ $okHid['pct'] ? 'محجوب' : ($okr['pct'] === null ? '—' : $okr['pct'] . '٪') }}</b> متوسط موزون، {{ $okr['measured'] === null ? $okr['count'] . ' نتيجة' : $okr['measured'] . ' مقيسة من ' . $okr['count'] }}@if ($okr['pct'] !== null && (int) $row->progress !== $okr['pct'])، والرقم اليدوي في السجل {{ (int) $row->progress }}٪ يخالف المحسوب@endif</p>
    <ul class="wq-kr">@foreach ($okr['krs'] as $kr)<li><a href="{{ route('m.show', ['krs', $kr['id']]) }}">{{ $kr['title'] }}</a><small>{{ FieldMask::text('krs', 'status', $kr['status'] ?: '—') }}@if ($kr['auto'])، <span title="القيمة تُحسب من مؤشر مرتبط">آلي</span>@endif</small>
        <div class="wq-run {{ $kr['pct'] === null ? 'unk' : '' }}" aria-hidden="true"><i style="--w:{{ min(100, max(0, (int) $kr['pct'])) }}%"></i></div>
        <p class="mono">{{ $okNum('currentValue', $kr['current']) }} {{ $kr['unit'] }}<span>{{ $okHid['kr'] ? 'محجوب' : ($kr['pct'] === null ? '—' : $kr['pct'] . '٪') }}</span><b>{{ $okNum('targetValue', $kr['target']) }}</b></p>
        @if (! $okHid['kr'] && $kr['pct'] === null && $kr['start'] === null && $kr['current'] !== null && $kr['target'] !== null)<small>غير محدد: القيمة فوق الهدف ولا بداية مسجلة. @if (hub_can(auth()->user(), 'krs', 'e'))<a href="{{ route('m.edit', ['krs', $kr['id']]) }}">سجّل قيمة البداية</a>@endif</small>@endif</li>@endforeach</ul>@endif</section>
