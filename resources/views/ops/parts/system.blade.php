@php /* عتبةُ تلوين القرص هي عتبةُ نموذج الصحّة نفسُها (WP-2.1) — كانت «85» مضمّنةً هنا نسخةً ثانية؛ والقراءةُ داخل rescue فلا تسقط الشاشة إن سقطت قاعدةُ الإعدادات */
$diskWarn = max(1, (int) rescue(fn () => setting('ops.disk_warn', 85), 85, false)); @endphp
<div class="tc-gauge">
    {{-- ثلاثةُ خزاناتٍ بمستواها، ثم قراءاتٌ لا سقفَ لها --}}
    <div class="tank {{ ($cpu['tone'] ?? '') === 'bad' ? 't-bad' : 't-ok' }}"><i aria-hidden="true" style="--l:{{ $cpu['ok'] ? min(100, $cpu['pct']) : 0 }}%"></i>
        <div><small>طاقة المعالج</small><b class="{{ ($cpu['tone'] ?? '') === 'bad' ? 'txt-bad' : '' }}">{{ $cpu['ok'] ? $cpu['pct'] . '٪' : '—' }}</b><span>{{ $cpu['cores'] }} نواة{{ $cpu['ok'] ? '، حمل ' . $cpu['load1'] . ' / ' . $cpu['load5'] . ' / ' . $cpu['load15'] : '' }}</span>@if ($cpu['ok'])<span>{{ $cpu['band'] }}، الحمل لدقيقة و٥ و١٥</span>@endif</div></div>
    <div class="tank {{ ($mem['tone'] ?? '') === 'bad' ? 't-bad' : 't-ok' }}"><i aria-hidden="true" style="--l:{{ $mem['ok'] ? min(100, $mem['pct']) : 0 }}%"></i>
        <div><small>ذاكرة النظام</small><b class="{{ ($mem['tone'] ?? '') === 'bad' ? 'txt-bad' : '' }}">{{ $mem['ok'] ? $mem['pct'] . '٪' : $fmt($mem['php_peak']) }}</b><span>{{ $mem['ok'] ? $fmt($mem['used']) . ' من ' . $fmt($mem['total']) : 'غير متاحة — تُعرض ذروة الطلب' }}</span>@if ($mem['ok'])<span>متاح {{ $fmt($mem['avail']) }}، ذروة هذا الطلب {{ $fmt($mem['php_peak']) }}</span>@endif</div></div>
    <div class="tank {{ ($sys['disk_pct'] ?? 0) > $diskWarn ? 't-bad' : 't-ok' }}"><i aria-hidden="true" class="mk" style="--l:{{ min(100, $sys['disk_pct'] ?? 0) }}%;--k:{{ $diskWarn }}%"></i>
        <div><small>القرص</small><b class="{{ ($sys['disk_pct'] ?? 0) > $diskWarn ? 'txt-bad' : '' }}">{{ $sys['disk_pct'] !== null ? $sys['disk_pct'] . '٪' : '—' }}</b><span>متاح {{ $fmt($sys['disk_free']) }} من {{ $fmt($sys['disk_total']) }}</span><span>خطُّ التنبيه {{ $diskWarn }}٪</span></div></div>
    <dl>
        <div><dt>زمن استجابة القاعدة ({{ $db['driver'] }})، حجمها {{ $fmt($db['size']) }}</dt><dd class="{{ $db['ok'] ? '' : 'txt-bad' }}">{{ $db['ok'] ? $db['ms'] . 'ms' : 'متعطلة!' }}</dd></div>
        <div><dt>على النظام الآن (٥ دقائق)، {{ $live['today'] }} دخول اليوم</dt><dd>{{ $live['now'] }}</dd></div>
        {{-- (WP-2.7 · §25) $errs تصل null حين يسقط جدول الأخطاء — «غير متاح» لا صفرٌ كاذب --}}
        <div><dt><a href="{{ route('errors.index') }}">خطأ جديد بانتظار المراجعة ←</a></dt><dd class="{{ ($errs['new'] ?? 0) ? 'txt-bad' : '' }}">{{ is_null($errs) ? 'غير متاح' : $errs['new'] }}</dd></div>
        <div><dt>تشغيل الخادم، PHP {{ $sys['php'] }}</dt><dd>{{ $sys['uptime'] ? floor($sys['uptime'] / 86400) . ' يوم' : '—' }}</dd></div>
    </dl>
</div>
