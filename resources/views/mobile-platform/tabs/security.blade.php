{{-- الأمن والتليمتري (§32–36): موقفُ أمنِ المصادقة، تدقيقُ الجوال (source=mobile) مُرشَّحاً
     مُصفَّحاً، وتبنّي الإصدارات الحقيقيّ. يُعيد استعمالَ سجلِّ التدقيق وSecurityEvents —
     لا مخزنَ ثانٍ، لا سرّ. قيمٌ حقيقيّةٌ فقط (صادقٌ فارغٌ قبل الإطلاق). --}}
@php
    use App\Support\Mobile\MobilePlatform;
    $dt = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('m-d H:i') : '—';
    $sevTone = fn ($s) => ['high' => 'bad', 'warning' => 'wn', 'notice' => 'i', 'info' => 'g'][$s] ?? 'g';
    $outTone = fn ($o) => ['success' => 'ok', 'failed' => 'bad', 'denied' => 'wn'][$o] ?? 'g';
    // فئاتٌ أمنيّةٌ ذاتُ صلةٍ بالجوال للترشيح (تُتحقَّق خادميّاً ضد SecurityEvents)
    $cats = ['security' => 'الأمنيّة كلُّها', 'AUTH_SUCCESS' => 'دخول ناجح', 'AUTH_FAILURE' => 'دخول فاشل',
        'MFA_CHALLENGE' => 'تحدّي MFA', 'MFA_FAILURE' => 'فشل MFA', 'STEP_UP_SUCCESS' => 'تصعيد ناجح',
        'STEP_UP_FAILURE' => 'فشل تصعيد', 'SESSION_REVOKED' => 'إبطالُ جلسة', 'LOGOUT' => 'خروج',
        'SUSPICIOUS_ACTIVITY' => 'نشاط مريب'];
@endphp

{{-- موقفُ أمنِ المصادقة (§32/§33) — حقائقُ العقد الحيّ + بطاقةُ الجاهزية --}}
<section class="tc-guard">
    <div class="tale">
        <h3>موقفُ أمنِ مصادقةِ الجوال</h3>
        <dl>
            <div><dt>نوعُ الجلسة</dt><dd>{{ $posture['auth']['type'] ?? '—' }} — مستقلّةٌ عن {{ $posture['auth']['independent_of'] ?? '/api/v1' }}</dd></div>
            <div><dt>رمزُ الوصول</dt><dd>قصيرُ الأجل، مُخزَّنٌ sha256 خادميّاً، لا يُسجَّل قط</dd></div>
            <div><dt>دفاعُ التدوير</dt><dd>{{ $posture['auth']['refresh_token']['reuse_defense'] ?? '—' }}</dd></div>
            <div><dt>MFA / Step-Up</dt><dd>{{ implode('، ', (array) ($posture['auth']['mfa']['methods'] ?? [])) }} / {{ implode('، ', (array) ($posture['auth']['step_up']['methods'] ?? [])) }}</dd></div>
        </dl>
        <a class="btn ghost xs" href="{{ route('control.index') }}">مركزُ التحكّم — السجلّ الأمنيّ الكامل ←</a>
    </div>
    <ul class="tc-checks">
        @foreach ($posture['rows'] as $row)
            <li class="{{ ['ok' => 't-ok', 'wn' => 't-wn', 'bad' => 't-bad'][MobilePlatform::TONE[$row['state']] ?? 'g'] ?? 't-g' }}"><b>{{ $row['label'] }}</b><span class="tc-lamp">{{ MobilePlatform::LABEL[$row['state']] ?? $row['state'] }}</span></li>
        @endforeach
    </ul>
</section>

{{-- تبنّي الإصدارات والمنصّات (§36) — تليمتري حقيقيّ (صادقٌ فارغٌ قبل الإطلاق) --}}
<section class="tc-plain">
    <h3>تبنّي الإصدارات والمنصّات <small>{{ number_format($adoption['active_7d']) }} نشطة في ٧ أيام من {{ number_format($adoption['total']) }} تنصيباً</small></h3>
    @if ($adoption['total'] === 0)
        <p class="tc-none">لا تنصيباتِ جوالٍ بعد — يظهر التبنّي حين يُطلَق التطبيق.</p>
    @else
        <div class="tc-two">
            <ul class="tc-av">@foreach ($adoption['platforms'] as $p => $n)<li class="t-ok" style="--w:{{ max(1, round($n * 100 / $adoption['total'])) }}%"><span>{{ strtoupper($p) }}</span><b>{{ number_format($n) }}</b></li>@endforeach</ul>
            <ul class="tc-av">@foreach ($adoption['versions'] as $v => $n)<li class="t-g" style="--w:{{ max(1, round($n * 100 / $adoption['total'])) }}%"><span class="mono">{{ $v }}</span><b>{{ number_format($n) }}</b></li>@endforeach</ul>
        </div>
    @endif
</section>

{{-- تدقيقُ الجوال (§35) + أحداثٌ أمنيّة (§34) — source=mobile، أعمدةٌ آمنة --}}
<section class="tc-plain">
    <h3>تدقيقُ الجوال <small>{{ number_format($auditStats['total']) }} قيداً آخرَ {{ $auditStats['days'] }} يوماً، منها {{ number_format($auditStats['security']) }} أمنيّة</small></h3>
    @if (! empty($auditStats['top_categories']))
        <ul class="tc-facts">@foreach ($auditStats['top_categories'] as $cat => $n)<li><b>{{ number_format($n) }}</b>{{ MobilePlatform::categoryLabel($cat) }}</li>@endforeach</ul>
    @endif

    <form method="GET" class="tc-pick">
        <input type="hidden" name="tab" value="security">
        <select class="inp" name="category" aria-label="الفئة">
            <option value="">كلُّ الفئات</option>
            @foreach ($cats as $val => $label)
                <option value="{{ $val }}" @selected($filters['category'] === $val)>{{ $label }}</option>
            @endforeach
        </select>
        <select class="inp" name="outcome" aria-label="المآل">
            <option value="">كلُّ المآلات</option>
            <option value="success" @selected($filters['outcome'] === 'success')>ناجح</option>
            <option value="failed" @selected($filters['outcome'] === 'failed')>فاشل</option>
            <option value="denied" @selected($filters['outcome'] === 'denied')>مرفوض</option>
        </select>
        <button class="btn ghost sm" type="submit">ترشيح</button>
    </form>

    <ol class="tc-shots">
        @forelse ($audit as $a)
            <li class="{{ ['ok' => 't-ok', 'wn' => 't-wn', 'bad' => 't-bad'][$outTone($a->outcome)] ?? 't-g' }}">
                <time class="mono">{{ $dt($a->created_at) }}</time><span class="tc-lamp">{{ $a->outcome ?: '—' }}</span>
                <span><b>{{ $a->user_name ?? '—' }}</b> {{ $a->action }}</span>
                <span>{{ MobilePlatform::categoryLabel($a->category) }} @if ($a->severity)<span class="bdg {{ $sevTone($a->severity) }}">{{ $a->severity }}</span>@endif</span>
                <span class="mono">{{ $a->ip ?: '—' }}</span></li>
        @empty
            <li class="nil">لا قيودَ تدقيقِ جوالٍ مطابقة</li>
        @endforelse
    </ol>
    {{ $audit->links('partials.pagination_simple') }}
    <p class="sub">قيودٌ ذاتُ <span class="mono">source=mobile</span> فقط — السكّةُ القائمة (لا مخزنَ ثانٍ)، بأعمدةٍ آمنة (لا before/after).</p>
</section>
