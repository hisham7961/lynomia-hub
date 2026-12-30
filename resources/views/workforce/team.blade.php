@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'فريقي اليوم')
@section('content')
<div class="hero">
    <div>
        <h2>🕗 فريقي اليوم <span class="sub mono">{{ $date ?? now()->toDateString() }}</span></h2>
        <div class="sub">من حضر، ومن أين، وماذا عمل، وما الذي تعثّر.</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn ghost sm" href="{{ route('reports.monthly', ['month' => now()->format('Y-m')]) }}">🗓️ الحضور الشهري</a>
        <a class="btn ghost sm" href="{{ route('m.index', 'attend') }}">📋 سجل الحضور</a>
        <a class="btn ghost sm" href="{{ route('m.index', 'updates') }}">📝 تحديثات العمل</a>
        <a class="btn ghost sm" href="{{ route('m.index', 'leaves') }}">🏝️ الإجازات</a>
    </div>
</div>

@php
    // عددٌ حُجب أصلُه عن الدور يُقال إنّه محجوب، لا صفر
    $num = fn (string $k, int $d = 0) => $n !== [] && ($n[$k] ?? null) === null ? 'محجوب' : number_format($n[$k] ?? 0, $d);
@endphp
<dl class="pe-count">
    <div class="top1"><dd>{{ $num('in') }}<small>من {{ number_format($n['emps'] ?? 0) }}</small></dd><dt>سجّل حضوراً من النشطين</dt></div>
    <div><dd>{{ $num('reported') }}</dd><dt>قدّم تقريراً</dt></div>
    <div><dd>{{ $num('noreport') }}</dd><dt>حاضرٌ بلا تقرير</dt></div>
    @if (($n['absence_report'] ?? 0) > 0)<div class="bad"><dd>{{ number_format($n['absence_report']) }}</dd><dt>غياب لعدم التقرير</dt></div>@endif
    <div><dd>{{ $num('leave') }}</dd><dt>في إجازة</dt></div>
    @if (isset($roll))
        @if (($roll['n']['excused'] ?? 0) > 0)<div><dd>{{ number_format($roll['n']['excused']) }}</dd><dt>مأذون</dt></div>@endif
        @if (isset($roll['n']['away']))<div><dd>{{ number_format($roll['n']['away']) }}</dd><dt>لم يختم (الإجازات محجوبة)</dt></div>
        @else<div class="{{ $roll['n']['absent'] ? 'bad' : '' }}"><dd>{{ number_format($roll['n']['absent']) }}</dd><dt>غائب بلا عذر</dt></div>@endif
    @endif
    <div><dd>{{ $num('hours', 1) }}</dd><dt>ساعة مسجَّلة</dt></div>
    @if (($n['blockers'] ?? 0) > 0)<div class="bad"><dd>{{ number_format($n['blockers']) }}</dd><dt>عائقاً مُبلَّغاً</dt></div>@endif
</dl>

{{-- نداءُ اليوم (الجولة ١ · F9): «من غائبٌ اليوم؟» بالأسماء — محسوبٌ بالفرق:
     النشطون − من له ختمُ حضورٍ − من في إجازةٍ معتمدة = غائبٌ بلا عذر --}}
@if (isset($roll))
<section class="pe-floor" aria-label="نداء اليوم">
    <h3>نداء اليوم</h3>
    @if ($roll['weekend'])
        <p class="say">اليومُ عطلةٌ أسبوعية — لا يُحتسب غيابٌ بلا عذر.</p>
    @elseif ($roll['not_started'] ?? false)
        {{-- الجولة ٢ · G12: النداءُ في الفجر كان يعلن الجميعَ غائبين قبل أن يبدأ الدوام --}}
        <p class="say">لم يبدأ الدوامُ بعد
            @if (! empty($roll['start_at'])) (يبدأ {{ $roll['start_at'] }}) @endif
            — لا يُعلَن غيابٌ قبل موعده.</p>
    @elseif (! $roll['any_stamp'] && ! count($roll['buckets']['leave'] ?? []))
        <p class="say">لا بيانات حضور بعد — لم يُسجَّل أيُّ ختمٍ اليوم.</p>
    @endif
    <div class="rooms">
        @foreach (array_filter([
            'present' => ['✅ حاضر', 'ok'],
            'late' => ['🕘 متأخر', 'wn'],
            'leave' => ['🏝️ في إجازة', 'ac'],
            // مأذون: عذرٌ **معتمَدٌ** ليس إجازةَ خصم («إذن خروج»/«عمل عن بعد»).
            // كان صاحبُه يسقط في «غائبٌ بلا عذر» لأنّ لا فئةَ له — فكان اعتمادُ
            // الطلبِ يسوء بحاله: المعلَّقُ «بانتظار قرار» والمعتمَدُ «بلا عذر» (X1)
            'excused' => ['🪪 مأذون', 'ac'],
            // بانتظارِ قرار: طلبُ إذنٍ/إجازةٍ لم يُبتّ بعد — ليس غياباً بلا عذر (G12)
            'pending' => ['⏳ بانتظار قرار', 'wn'],
            // لم يختم بعدُ والدوامُ في أوّله — تظهر قبل بدء الدوام وحدَها
            'not_yet' => ['🕗 لم يختم بعد', 'g'],
            'absent' => ['❌ غائب بلا عذر', 'bad'],
            // الإجازاتُ محجوبةٌ عن القارئ: يُقال إنّه لم يختم، ولا يوصف غائباً
            'away' => ['لم يختم، والإجازات محجوبة عن دورك', 'g'],
            'noreport' => ['📝 حاضر بلا تقرير', 'wn'],
        ], fn ($v, $k) => isset($roll['buckets'][$k])
            && (count($roll['buckets'][$k]) || ! in_array($k, ['pending', 'not_yet', 'excused'], true)),
            ARRAY_FILTER_USE_BOTH) as $k => [$label, $tone])
            <section class="{{ ['present' => 'h-teal', 'late' => 'h-amber', 'leave' => 'h-sky', 'excused' => 'h-sky', 'pending' => 'h-violet', 'absent' => 'h-coral', 'noreport' => 'h-amber'][$k] ?? 'h-graphite' }} {{ count($roll['buckets'][$k]) ? '' : 'void' }}" style="--n:{{ min(6, max(1, count($roll['buckets'][$k]))) }}">
                <h4>{{ $label }} <b>{{ count($roll['buckets'][$k]) }}</b></h4>
                <ul>@foreach ($roll['buckets'][$k] as $p)<li><i aria-hidden="true">{{ mb_substr(preg_replace('/[^\p{L}]+/u', '', $p['name']) ?: '؟', 0, 1) }}</i>{{ $p['name'] }}</li>@endforeach</ul>
            </section>
        @endforeach
    </div>
</section>
@elseif ($rows)
<section class="pe-floor" aria-label="نداء اليوم"><h3>نداء اليوم</h3><p class="say">الحضور {{ FieldMask::TEXT }}.</p></section>
@endif

{{-- يومُ كلِّ موظفٍ خيطاً على ساعاته: الختمُ بدايتُه، والانصرافُ نهايتُه، والتقريرُ والحكمُ بعده --}}
@php $hm = fn ($t) => preg_match('/^(\d{1,2}):(\d{2})/', (string) $t, $mm) ? $mm[1] * 60 + $mm[2] : null;
    $pct = fn ($m) => round(max(0, min(1440, $m)) / 14.4, 2); $nowM = ($date ?? now()->toDateString()) === now()->toDateString() ? now()->hour * 60 + now()->minute : null; @endphp
<section class="pe-threads">
    <h3>اليوم موظفاً موظفاً</h3>
        @forelse ($rows as $r)
            @php $a = $r['att']; $c = $r['comp']; $hid = $c['hid'];
                // النغمةُ من الكاتبِ (N-29) — لا خريطةَ لكلِّ شاشة. و«مأذون» نغمةُ
                // الإجازةِ نفسُها (ac) فالعينُ تقرأ في الجدولِ ما قرأته في النداء.
                $effTone = $c['tones']['effective'];
                $repTone = $c['tones']['compliance'];
            @endphp
            @php $mi = $hm($c['time_in']); $mo = $hm($c['time_out']); $end = $mo ?? $nowM; @endphp
        <article>
            <div class="who"><b>{{ FieldMask::title('hr', $r['emp']) }}</b>@if ($r['emp']->dept)<small>{{ $r['emp']->dept }}</small>@endif</div>
            <div class="thread">@if ($nowM !== null)<u style="left:{{ $pct($nowM) }}%"></u>@endif
                @if ($mi !== null && ! isset($hid['out']))<i class="{{ $mo === null ? 'live' : '' }}" style="left:{{ $pct($mi) }}%;width:{{ $end !== null && $end > $mi ? $pct($end) - $pct($mi) : 1 }}%"></i>@endif
                <span class="mono">{{ isset($hid['in']) ? 'محجوب' : ($c['time_in'] ?: '—') }} – {{ isset($hid['out']) ? 'محجوب' : ($c['time_out'] ?: '—') }}</span></div>
            <div class="st">
                    @if (isset($hid['status']))
                        <span class="bdg">{{ isset($hid['came']) ? 'محجوب' : ($c['checked_in'] ? 'حاضر' : 'لم يسجّل بعد') }}</span>
                    @elseif ($c['physical'])
                        <span class="bdg {{ $c['tones']['physical'] }}">{{ $c['physical'] }}</span>
                    @elseif (! empty($r['night']))
                        {{-- ورديّةٌ عبرت منتصفَ الليل وما تزال مفتوحة — لا «لم يسجّل بعد» --}}
                        <span class="bdg ok" title="ورديّةٌ بدأت أمس وما تزال مفتوحة">🌙 على رأس العمل{{ isset($hid['in']) ? '' : ' منذ ' . $r['night']->time_in . ' (أمس)' }}</span>
                    @else
                        <span class="bdg wn">لم يسجّل بعد</span>
                    @endif
                    @if ($r['blockers'])<span class="bdg bad" title="بنود فيها مشكلات مُبلَّغة">🚧 {{ $r['blockers'] }}</span>@endif
            </div>
            <div class="rep"><small>التقرير</small><span class="bdg {{ $repTone }}">{{ $c['labels']['compliance'] }}</span>
                @if ($c['late'])<span class="bdg wn" title="قُدِّم بعد المهلة">متأخّر</span>@endif
                    @if ($c['review']['needs_revision']) <span class="bdg wn">تنقيح ×{{ $c['review']['needs_revision'] }}</span>
                    @elseif ($c['review']['accepted'] && ! $c['review']['pending']) <span class="bdg ok">مقبول</span>
                    @elseif ($c['review']['pending']) <span class="bdg">بانتظار</span>
                    @endif
            </div>
            <div class="eff"><small>المحتسَبة</small>
                    @if ($c['verdict_pending'] ?? false)
                        {{-- لم يبدأ الدوامُ بعد — النداءُ أعلاه يقولها، فلا يخالفه الجدول (N-27) --}}
                        <span class="bdg" title="لم يبدأ الدوامُ بعد — لا يُعلَن حكمٌ قبل موعده">—</span>
                    @else
                        <span class="bdg {{ $effTone }}" title="{{ $c['reason'] }}">{{ $c['labels']['effective'] }}</span>
                    @endif
            </div>
            <div class="did">@if ($r['entries']){{ $r['entries'] }} {{ $r['entries'] > 2 ? 'بنود' : 'بند' }}@endif @if ($r['hours'])<b class="mono">{{ number_format($r['hours'], 1) }} س</b>@endif
                @if (count($r['projects']))<small>{{ \Illuminate\Support\Str::limit(implode('، ', $r['projects']), 34) }}</small>@endif</div>
            <div class="go">
                    @if ($r['emp']->user_id || FieldMask::hidden('hr', 'userId'))
                        <a class="btn ghost xs" href="{{ route('reports.day', ['emp' => $r['emp']->id, 'date' => $date]) }}" title="تفصيل اليوم: الحضور والتقرير والمراجعة">↗</a>
                    @elseif ($a)
                        <a class="btn ghost xs" href="{{ route('m.show', ['attend', $a->id]) }}" title="سجل اليوم">↗</a>
                    @endif
            </div>
        </article>
        @empty
            <p class="sub">لا موظفين نشطين في نطاقك.</p>
        @endforelse
</section>
<details class="pe-how"><summary>ما الفرق بين الحضور والحالة المحتسَبة؟</summary><p>
        <b>الحضورُ الفيزيائيّ</b> لا يُطمَس أبداً؛ <b>التقرير</b> امتثالٌ منفصل؛ و<b>الحالة المحتسَبة</b>
        أثرُ السياسة بعد المهلة (حضورٌ بلا تقرير ⇐ غياب بسبب عدم التقرير). التصحيحُ من تعديل السجل
        نفسِه بأثرٍ مدقَّق — لا تعديلَ صامتاً. <a href="{{ route('reports.index') }}">مركز التقارير اليومية ↗</a>
        <br>والنداء: النشطون − من ختم − من في إجازة = غائبٌ بلا عذر.</p></details>
@endsection
