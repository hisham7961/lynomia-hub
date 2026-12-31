import os
def w(p,s): open(p,'w').write(s.lstrip('\n'))
C=r"\Illuminate\Support\Carbon::parse"
def head(title,h,sub,crumb,acts=''):
    a = f'\n    <div class="se-hd">{acts}</div>' if acts else ''
    return f"""
@extends('layouts.app')
@section('title', '{title}')
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span>@include('security.parts.root_crumb')<span aria-hidden="true">‹</span><b>{crumb}</b></nav>
        <h2>{h}</h2>
        <div class="sub">{sub}</div>
    </div>{a}
</div>
"""
MAIL=lambda n,m: f"@if ($emailMode !== 'hide' && {m})<bdi class=\"mono\">{{{{ $emailMode === 'mask' ? \\App\\Support\\Security\\SecurityFindings::maskPII({m}) : {m} }}}}</bdi>@endif"
def ago(x,e="'—'"): return f"{{{{ {x} ? {C}({x})->diffForHumans() : {e} }}}}"

# أداةُ الفرز بلا رأس جدول
w('parts/sortbar.blade.php',r"""
{{-- فرزُ القوائم التي ليست جداول — نظيرُ cc/th بالمعاملات نفسِها: $cols = [col => label]، $default.
     يعكس الاتجاهَ على النشط، ويحفظ باقي المعاملات ويُسقط الترقيم. --}}
@php
    $sbCur = (string) request()->query('sort', $default ?? '');
    $sbDir = strtolower((string) request()->query('dir')) === 'asc' ? 'asc' : 'desc';
    $sbQ = collect(request()->query())->except(['sort', 'dir', 'page'])->filter(fn ($v) => ! is_array($v))->all();
@endphp
<nav class="se-sort" aria-label="الفرز">
    @foreach ($cols as $sbC => $sbL)
        @php $sbOn = $sbCur === $sbC; @endphp
        <a href="{{ request()->url() . '?' . http_build_query($sbQ + ['sort' => $sbC, 'dir' => ($sbOn && $sbDir === 'desc') ? 'asc' : 'desc']) }}"
           @if ($sbOn) aria-current="true" @endif>{{ $sbL }}@if ($sbOn)<span aria-hidden="true"> {{ $sbDir === 'asc' ? '↑' : '↓' }}</span><span class="vh"> {{ $sbDir === 'asc' ? 'تصاعدياً' : 'تنازلياً' }}</span>@endif</a>
    @endforeach
</nav>
""")
w('parts/dev.blade.php',r"""
{{-- رسمُ جهازٍ من وصفه: هاتفٌ أو حاسوب، وشاشتُه حالتُه — $ua النصّ، $st: live|idle|off|ok|wait --}}
<span class="se-dev {{ $st ?? 'idle' }} {{ preg_match('/iPhone|Android|Mobile|iPad|iOS/i', (string) ($ua ?? '')) ? 'ph' : '' }}" aria-hidden="true"><i></i></span>
""")

# ─── المركز ───
w('parts/header.blade.php',r"""
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span><b>مركز الأمان</b></nav>
        <h2>🛡️ مركز الأمان</h2>
        <div class="sub">ما المكسور الآن، ومن يصلحه، ومن هو داخلٌ في هذه اللحظة</div>
    </div>
</div>
@if ($lockdown)<div class="se-alarm" role="status">⚠️ قفل الطوارئ مفعّل — لا يستطيع أحد سوى المالكين الوصول للنظام الآن</div>@endif
""")
w('parts/freeze.blade.php',r"""
{{-- ثلاثُ فراملَ مستقلّة: كلُّ رافعةٍ تشدّ واحدةً وحدَها، والمشدودةُ تنزل وتحمرّ --}}
<section class="se-brakes" aria-labelledby="se-br">
    <h3 id="se-br">مكابح الطوارئ</h3>
    <div>
        <form method="POST" action="{{ route('security.lockdown') }}" class="{{ $lockdown ? 'on' : '' }}"
              data-confirm="{{ $lockdown ? 'رفع قفل الطوارئ وإعادة الوصول للجميع؟' : 'تفعيل قفل الطوارئ؟ كل الجلسات غير المالكة ستُعلّق فوراً!' }}">
            @csrf
            <button type="submit"><i aria-hidden="true"></i><b>{{ $lockdown ? 'رفع قفل الطوارئ (مفعّل الآن!)' : 'قفل طوارئ' }}</b><small>يُخرج الجميع إلا المالكين</small></button>
        </form>
        @foreach ([['exports', 'تصدير البيانات', $freezeExports], ['tokens', 'سكّ مفاتيح API', $freezeTokens]] as [$fk, $flabel, $fon])
            <form method="POST" action="{{ route('security.freeze', $fk) }}" class="{{ $fon ? 'on' : '' }}"
                  data-confirm="{{ $fon ? 'رفعُ تجميد ' . $flabel . '؟ سيُعاد تفعيلُه — قد يُطلب تأكيدُ الهوية.' : 'تجميدُ ' . $flabel . ' فوراً؟' }}">
                @csrf
                <button type="submit"><i aria-hidden="true"></i><b>{{ $fon ? 'رفع تجميد ' . $flabel . ' (مجمَّد الآن!)' : 'تجميد ' . $flabel }}</b><small>{{ $fon ? 'يُصَدّ بالرمز ٤٢٣ حتى يُرفع من هنا' : 'يعمل الآن' }}</small></button>
            </form>
        @endforeach
    </div>
    <p>الشدُّ فوريّ، والرفعُ يتطلّب تأكيدَ الهوية، وكلاهما في التدقيق.</p>
</section>
""")
w('parts/posture.blade.php',r"""
{{-- وضعية الأمان: لوحةُ حُكم — المكسورُ بعلاجه أولاً، والتحذيرُ بعده، والسليمُ سطرٌ يُفتح --}}
@php $pg = collect($posture)->groupBy('tone'); @endphp
<section class="se-post" aria-labelledby="se-po">
    <header class="lead">
        <h3 id="se-po">وضعية الأمان</h3>
        <div class="se-score"><b>{{ $summary['score'] }}</b><span>٪ من الفحوص سليم</span></div>
        <div class="se-cells" aria-hidden="true">@foreach (['bad', 'wn', 'ok'] as $pt)@foreach ($pg[$pt] ?? [] as $c)<i class="{{ $pt }}"></i>@endforeach @endforeach</div>
        <ul><li class="bad"><b>{{ $summary['bad'] }}</b> مكسور</li><li class="wn"><b>{{ $summary['wn'] }}</b> تحذير</li><li class="ok"><b>{{ $summary['ok'] }}</b> سليم</li></ul>
    </header>
    <div class="se-fix">
        @foreach (['bad', 'wn'] as $pt)
            @foreach ($pg[$pt] ?? [] as $c)
                <article class="{{ $pt }}">
                    <h4><span class="vh">{{ $pt === 'bad' ? 'مكسور: ' : 'تحذير: ' }}</span>{{ $c['label'] }}@if ($c['value'] || $c['n'])<em>{{ $c['value'] ?: $c['n'] }}</em>@endif</h4>
                    <p>{{ $c['why'] }}</p>
                    @if ($c['fix'])<p class="se-do"><b>العلاج:</b> {{ $c['fix'] }}</p><a class="btn sm {{ $pt === 'bad' ? 'p' : '' }}" href="{{ $c['url'] }}">اذهب لإصلاحه ←</a>@endif
                </article>
            @endforeach
        @endforeach
        @if (! $summary['bad'] && ! $summary['wn'])<p class="se-calm">كلُّ الفحوص سليمة. لا شيء يحتاج إصلاحاً الآن.</p>@endif
    </div>
    @if (count($pg['ok'] ?? []))
        <div class="se-okl">
            @foreach ($pg['ok'] as $c)<details><summary>{{ $c['label'] }}@if ($c['value'] || $c['n']) <em>{{ $c['value'] ?: $c['n'] }}</em>@endif</summary><p>{{ $c['why'] }}</p></details>@endforeach
        </div>
    @endif
</section>
""")
w('parts/kpis.blade.php',r"""
{{-- (WP-4.5 · §2.1) كلُّ رقمٍ من مصدره الواحد في المتحكّم ($cards) وخلفه بابُ مركزه — فهرسُ أبوابٍ لا رفُّ أرقام --}}
<nav class="se-doors" aria-label="لوحة القيادة: مراكز الأمان">
    @foreach ($cards as $c)
        @php $tag = empty($c['url']) ? 'span' : 'a'; @endphp
        <{{ $tag }} @if ($tag === 'a') href="{{ $c['url'] }}" @endif class="{{ $c['tone'] ?? '' }}" @if (! empty($c['hint'])) title="{{ $c['hint'] }}" @endif><b>{{ $c['value'] }}</b><span>{{ $c['label'] }}@if (! empty($c['sub']))<small>{{ $c['sub'] }}</small>@endif</span></{{ $tag }}>
    @endforeach
</nav>
""")
w('parts/exposure.blade.php',r"""
{{-- خريطةُ الانكشاف: من يطاله اختراقُ حسابٍ واحد — قطرُ الدائرة درجتُه، والعواملُ تفسّرها --}}
<section class="se-sec">
    <header><h3>لو سُرق حسابٌ واحد، ماذا يطال؟</h3>
        <p><b class="{{ $exposureSummary['high'] ? 'bad' : '' }}">{{ $exposureSummary['exposed'] }}</b> حسابٌ منكشف، <b>{{ $exposureSummary['owners'] }}</b> مالك، <b class="{{ $exposureSummary['no2fa'] ? 'bad' : '' }}">{{ $exposureSummary['no2fa'] }}</b> بلا تحقّقٍ ثنائي، <b>{{ $exposureSummary['live'] }}</b> حيٌّ الآن</p></header>
    @if (empty($exposure))
        <p class="se-calm">لا حساباتٍ عالية الامتياز خارج المالك — انكشافٌ ضيّق.</p>
    @else
        <ul class="se-blast">
            @foreach ($exposure as $x)
                <li class="{{ $x['band'] }}" style="--s:{{ min(100, max(18, (int) $x['score'])) }}">
                    <span class="se-ring"><b>{{ $x['score'] }}</b><span class="vh"> درجة الانكشاف</span></span>
                    <div><b>{{ $x['name'] }}</b>@if ($x['is_owner'])<em>مالك</em>@endif @if (! $x['twofa'])<em class="wn" title="بلا تحقّقٍ بخطوتين">بلا 2FA</em>@endif @if ($x['locked'])<em>مقفل</em>@endif
                        <bdi class="mono ltr">{{ $x['email'] }}</bdi>
                        <p>{{ $x['role'] }}، {{ $x['scope_label'] }}. حيّ على {{ $x['live'] }} من {{ $x['devices'] }} جهاز</p>
                        @if ($x['flag_labels'])<p class="se-fl">{{ implode('، ', $x['flag_labels']) }}</p>@endif
                        <details><summary>لماذا هذه الدرجة</summary><p>{{ implode(' · ', $x['factors']) }}</p></details></div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
""")
w('parts/radar.blade.php',r"""
{{-- رادارُ الكشف الحيّ: من طرق باباً لا يملك مفتاحه — وصولٌ مرفوض (٤٠٣) وتخمينُ روابط --}}
<section class="se-sec">
    <header><h3>من طرق باباً لا يملك مفتاحه <small>٧ أيام</small></h3>
        <p><b class="{{ $radar['total'] ? 'bad' : '' }}">{{ $radar['total'] }}</b> محاولة مرفوضة من <b>{{ $radar['ips'] }}</b> عنوان، <b>{{ $radar['anon'] }}</b> من غير مستخدم</p>
        <a class="btn ghost sm" href="{{ route('security.ips') }}">ذكاء العناوين ←</a></header>
    @if ($threats->count())
        <div class="se-warn"><b>عناوين تكرّر الطرق</b> <span>تعدُّدُ الأهداف تقصٍّ لا خطأ: راجعها وفكّر في حصر الوصول بالشبكة.</span>
            <ul>@foreach ($threats as $t)<li><bdi class="mono ltr">{{ $t->ip }}</bdi> — {{ $t->hits }} محاولة على {{ $t->targets }} مسار{{ (int) $t->anon ? '، ' . $t->anon . ' من غير مستخدم' : '' }}</li>@endforeach</ul></div>
    @endif
    <ol class="se-log">
        @forelse ($denials as $d)
            <li class="{{ $d->kind === 'تخمين رابط' ? 'wn' : 'bad' }}"><time>{{ \Illuminate\Support\Carbon::parse($d->created_at)->diffForHumans() }}</time>
                <span><b>{{ $d->uname ?? 'زائرٌ غير مستخدم' }}</b> {{ $d->kind }}</span>
                <bdi class="mono ltr" title="{{ $d->path }}">{{ $d->method }} {{ \Illuminate\Support\Str::limit($d->path, 44) }}</bdi>
                <bdi class="mono ltr">{{ $d->ip ?: '—' }}</bdi></li>
        @empty
            <li class="se-calm">لا محاولات وصولٍ مرفوضة. الرادار صافٍ.</li>
        @endforelse
    </ol>
</section>
""")
w('parts/events.blade.php',r"""
{{-- السجلُّ الأمنيّ الموحَّد: تصنيفٌ قانونيّ واحد فوق التدقيق ورادار المنع — لا جدولَ ثانٍ --}}
<section class="se-sec" id="secevents">
    <header><h3>السجل الأمني الموحّد <small>٧ أيام</small></h3>
        <form method="GET">
            <label class="vh" for="ev">تصفية بالحدث</label>
            <select class="inp" id="ev" name="ev" data-submit-on-change>
                <option value="">كل الأحداث ({{ array_sum($eventCounts) }})</option>
                @foreach (\App\Support\Security\SecurityEvents::CODES as $code => [$label, $sev])
                    <option value="{{ $code }}" @selected($eventCode === $code)>{{ $label }} · {{ $code }}@if (isset($eventCounts[$code])) ({{ $eventCounts[$code] }})@endif</option>
                @endforeach
            </select>
        </form></header>
    <nav class="se-codes" aria-label="أكثر الأحداث">
        @foreach (array_slice($eventCounts, 0, 8, true) as $code => $n)
            @php [$lbl, $sev] = \App\Support\Security\SecurityEvents::CODES[$code]; @endphp
            <a class="{{ \App\Support\Security\SecurityEvents::SEVERITY_TONE[$sev] }}" href="{{ route('security.index', ['ev' => $code]) }}#secevents" title="{{ $code }}" @if ($eventCode === $code) aria-current="true" @endif>{{ $lbl }} <b>{{ $n }}</b></a>
        @endforeach
    </nav>
    <ol class="se-log">
        @forelse ($events as $e)
            <li class="{{ $e['tone'] }}"><time>{{ \Illuminate\Support\Carbon::parse($e['at'])->diffForHumans() }}</time>
                <span><b>{{ $e['label'] }}</b> {{ $e['user'] ?? ($e['user_id'] ? 'مستخدم محذوف' : 'زائرٌ غير مستخدم') }}
                    <small>{{ $e['name'] }}@if ($e['module'])، {{ hub_mod($e['module'])['label'] ?? $e['module'] }}@endif</small></span>
                <bdi class="mono ltr">{{ $e['code'] }}@if (! empty($e['request_id']))<small title="معرّف الطلب">{{ $e['request_id'] }}</small>@endif</bdi>
                <span><bdi class="mono ltr">{{ $e['ip'] ?: '—' }}</bdi>
                {{-- §42.9 اكتشافٌ سياقيّ: صفُّ الحدث ← تفصيلُه القائم (security.event). الحارسُ يُعاد فحصُه في المتحكّم. --}}
                @if (! empty($e['id']))<a class="btn ghost xs" href="{{ route('security.event', [$e['source'], $e['id']]) }}" title="تفصيل الحدث الأمنيّ">عرض</a>@endif</span></li>
        @empty
            <li class="se-calm">لا أحداث أمنية{{ $eventCode ? ' من هذا النوع' : '' }} خلال ٧ أيام.</li>
        @endforelse
    </ol>
</section>
""")
w('parts/sessions.blade.php',r"""
<section class="se-sec">
    <header><h3>الداخلون وأجهزتهم <small>أول ٢٥، الأحدثُ ظهوراً</small></h3>
        <a class="btn ghost sm" href="{{ route('security.sessions') }}">مركز الجلسات ←</a>
        <a class="btn ghost sm" href="{{ route('security.devices') }}">الأجهزة ←</a></header>
    <ul class="se-shelf">
        @forelse ($sessions as $s)
            <li class="{{ $s->revoked ? 'off' : '' }}">
                @include('security.parts.dev', ['ua' => $s->device, 'st' => $s->revoked ? 'off' : ($s->live ? 'live' : 'idle')])
                <b>{{ $s->uname ?? '—' }}</b>
                <span class="se-st">{{ $s->revoked ? 'مُنهاة' : ($s->live ? 'نشطة الآن' : 'خاملة') }}@if ($s->mine) · جلستك@endif</span>
                <p title="{{ $s->device }}"><bdi class="mono ltr">{{ $s->ip ?: 'بلا عنوان' }}</bdi><br>دخلت {{ \Illuminate\Support\Carbon::parse($s->started_at)->diffForHumans() }}@if ($s->last_seen_at)<br>آخر ظهور {{ \Illuminate\Support\Carbon::parse($s->last_seen_at)->diffForHumans() }}@endif</p>
                @unless ($s->revoked || $s->mine)
                    <form method="POST" action="{{ route('security.session.revoke', $s->id) }}"
                          data-confirm="إنهاء هذه الجلسة؟ يخرج الجهاز عند أول طلب، ورمز «تذكّرني» يُدوَّر فتُنهى بقية أجهزة هذا المستخدم أيضاً.">
                        @csrf<button class="btn ghost xs dn">أنهِ الجلسة</button>
                    </form>
                @endunless
            </li>
        @empty
            <li class="se-calm">لا جلسات مسجلة</li>
        @endforelse
    </ul>
</section>
""")
w('parts/failed.blade.php',r"""
<section class="se-sec">
    <header><h3>آخر المحاولات الفاشلة</h3></header>
    @if ($knocking->count())
        <div class="se-warn"><b>عناوين تطرق أكثر من حساب</b> <span>تخمينٌ لا نسيان، والقفل مربوطٌ بالبريد لا بالعنوان فقد يكون إقفالاً متعمَّداً.</span>
            <ul>@foreach ($knocking as $k)<li><bdi class="mono ltr">{{ $k->ip }}</bdi> — {{ $k->hits }} محاولة على {{ $k->targets }} حساباً</li>@endforeach</ul></div>
    @endif
    <ol class="se-mini">
        @forelse ($failed as $f)
            <li title="{{ $f->device }}"><bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($f->name, 28) }}</bdi><span><bdi class="mono ltr">{{ $f->ip }}</bdi> · {{ \Illuminate\Support\Carbon::parse($f->created_at)->diffForHumans() }}</span></li>
        @empty
            <li class="se-calm">لا محاولات فاشلة</li>
        @endforelse
    </ol>
</section>
""")
w('parts/idle.blade.php',r"""
<section class="se-sec">
    <header><h3>مستخدمون خاملون <small>أول ١٠، +٦٠ يوماً بلا دخول</small></h3></header>
    <ol class="se-mini">
        @forelse ($idleUsers as $u)
            <li><b>{{ $u->name }}</b>@unless ($u->totp_enabled) <em title="بلا مصادقة ثنائية">بلا 2FA</em>@endunless
                <span><bdi class="mono ltr">{{ $u->email }}</bdi> · {{ $u->last_login_at ? 'آخر دخول ' . \Illuminate\Support\Carbon::parse($u->last_login_at)->diffForHumans() : 'لم يدخل قط' }}</span>
                <form method="POST" action="{{ route('security.user.revoke', $u->id) }}"
                      data-confirm="إنهاء كل جلسات «{{ $u->name }}» على كل الأجهزة؟">
                    @csrf<button class="btn ghost xs">أنهِ جلساته</button>
                </form></li>
        @empty
            <li class="se-calm">الجميع نشطون</li>
        @endforelse
    </ol>
    @if ($idleUsers->count())<p class="se-foot">أوقف من لم يعد يحتاج الوصول من صفحة <a href="{{ route('users.index', ['idle' => 1]) }}">المستخدمون</a>.</p>@endif
</section>
""")
w('parts/secrets.blade.php',r"""
<section class="se-sec">
    <header><h3>أسرار تحتاج تدويراً <small>أول ١٠، الأقدمُ تدويراً</small></h3>
        <a class="btn ghost sm" href="{{ route('security.secrets') }}">صحّة الأسرار كاملةً ←</a></header>
    <ol class="se-mini">
        @forelse ($staleSecrets as $s)
            <li><a href="{{ route('m.show', ['vault', $s->id]) }}">{{ \Illuminate\Support\Str::limit($s->title, 30) }}</a>
                <span>{{ $s->type }} · {{ $s->rotated_at ? 'آخر تدوير ' . \Illuminate\Support\Carbon::parse($s->rotated_at)->diffForHumans() : 'لم يُدوَّر منذ إنشائه ' . \Illuminate\Support\Carbon::parse($s->created_at)->diffForHumans() }}</span></li>
        @empty
            <li class="se-calm">كل الأسرار محدّثة</li>
        @endforelse
    </ol>
</section>
""")
w('parts/roles.blade.php',r"""
<section class="se-sec">
    <header><h3>الأدوار ومن يحملها</h3><a class="btn ghost sm" href="{{ route('roles.index') }}">إدارة الأدوار ←</a></header>
    <ol class="se-mini">
        @foreach ($roles as $r)
            <li><b>{{ $r->name }}</b>@if ($r->is_owner) <em>مالك — صلاحية مطلقة</em>@endif
                <span>{{ $r->users }} مستخدم · {{ $r->is_owner ? 'كل الوحدات' : $r->mods . ' وحدة' }}{{ $r->scope === 'proj' ? ' · محدود بمشاريعه' : '' }}{{ count($r->flags) ? ' · أعلام: ' . implode('، ', $r->flags) : '' }}</span></li>
        @endforeach
    </ol>
</section>
""")
w('parts/exports.blade.php',r"""
<section class="se-sec">
    <header><h3>ما خرج من النظام <small>آخر ٨ تصديرات</small></h3></header>
    <ol class="se-mini">
        @forelse ($exports as $e)
            <li><b>{{ $e->uname ?? '—' }}</b> {{ hub_mod($e->module)['label'] ?? $e->module }}
                <span>{{ $e->name }} · {{ \Illuminate\Support\Carbon::parse($e->created_at)->diffForHumans() }} · <bdi class="mono ltr">{{ $e->ip }}</bdi></span></li>
        @empty
            <li class="se-calm">لا عمليات تصدير بعد</li>
        @endforelse
    </ol>
</section>
""")
w('index.blade.php',r"""
@extends('layouts.app')
@section('title', 'مركز الأمان')
@section('content')
@include('security.parts.header')

{{-- وضعيةٌ بعلاجها، ثم المكابح، ثم أبوابُ المراكز --}}
@include('security.parts.posture')
@include('security.parts.freeze')
@include('security.parts.kpis')

{{-- من داخلٌ الآن، ومن يطاله الاختراق، ومن يطرق، وما وقع --}}
@include('security.parts.sessions')
@include('security.parts.exposure')
@include('security.parts.radar')
@include('security.parts.events')

<div class="se-duo">
    @include('security.parts.failed')
    @include('security.parts.idle')
    @include('security.parts.secrets')
    @include('security.parts.roles')
    @include('security.parts.exports')
</div>
@endsection
""")

# ─── الجلسات ───
s=open('sessions.blade.php').read()
s=s.replace('<div class="crow" style="margin-top:0">','<div class="se-hd">').replace('<div class="card">\n    <div class="crow" style="justify-content:space-between;flex-wrap:wrap;gap:8px">\n        <h3 style="margin:0">🧾 الجلسات <span class="sub">(الأحدث ظهوراً أولاً — بترتيبٍ ثابتٍ عبر الصفحات)</span></h3>','<div class="se-tools">\n        <h3>الأجهزة الداخلة <small>الأحدث ظهوراً أولاً</small></h3>').replace("""@include('partials.timerange', ['range' => $range])
    </div>
    <details class="sub" style="margin:8px 0" """,""" @include('partials.timerange', ['range' => $range])
    <details """).replace('<summary style="cursor:pointer">','<summary class="btn ghost sm">').replace(' class="filters" style="margin-top:8px"',' class="se-flt"').replace("""    </details>
    @include""","""    </details>
</div>
    @include""")
s=s.replace("""@include('partials.cc.kpis', ['items' => [
""","""<div class="se-kp">@include('partials.cc.kpis', ['items' => [
""").replace("['label' => 'عناوين شبكة', 'value' => $kpi['ips']],\n]])","['label' => 'عناوين شبكة', 'value' => $kpi['ips']],\n]])</div>").replace("links('partials.pagination') }}\n</div>","links('partials.pagination') }}")
w('sessions.blade.php',s)
w('parts/sessions_table.blade.php',r"""
{{-- (WP-4.4) رفُّ الجلسات أجهزةً — يتوقع: $rows (مُرقَّماً)، $emailMode (''|mask|hide)،
     $ipMasked، $isOwner. البريدُ والعنوانُ لغير المالك مطموسان إلزاماً (critic #9)،
     والمتصفّح/النظام من Devices::describe الواحد — لا محلِّلَ UA ثانياً. --}}
<ul class="se-shelf big">
    @forelse ($rows as $ses)
        <li class="{{ $ses->revoked ? 'off' : '' }}">
            @include('security.parts.dev', ['ua' => $ses->device, 'st' => $ses->revoked ? 'off' : ($ses->live ? 'live' : 'idle')])
            <b>{{ $ses->uname ?? '—' }}</b>
            @if ($emailMode !== 'hide' && $ses->uemail)<bdi class="mono se-ml">{{ $emailMode === 'mask' ? \App\Support\Security\SecurityFindings::maskPII($ses->uemail) : $ses->uemail }}</bdi>@endif
            <span class="se-st">{{ $ses->revoked ? 'مُنهاة' : ($ses->live ? 'نشطة الآن' : 'خاملة') }}@if ($ses->mine) · جلستك@endif</span>
            <p title="{{ $ses->device }}">{{ $ses->browser ?: '—' }}<br>
                @if (! $ses->ip)بلا عنوان@elseif ($ipMasked)‹عنوان محجوب›@else<bdi class="mono ltr">{{ $ses->ip }}</bdi>@endif
                @if ($ses->unusual)<em class="wn" title="عنوانٌ لم يألفه صاحبُ الجلسة في ذاكرة العناوين">غير معتادة</em>@endif</p>
            <p>بدأت {{ $ses->started_at ? \Illuminate\Support\Carbon::parse($ses->started_at)->diffForHumans() : '—' }}<br>آخر ظهور {{ $ses->last_seen_at ? \Illuminate\Support\Carbon::parse($ses->last_seen_at)->diffForHumans() : '—' }}<br>العمر {{ $ses->age }}</p>
            @if (! empty($ses->revoked_at ?? null))
                <p>أُنهيت {{ \Illuminate\Support\Carbon::parse($ses->revoked_at)->diffForHumans() }}@if (! empty($ses->revoke_reason ?? null))<br>{{ $ses->revoke_reason }}@endif</p>
            @elseif ($ses->revoked)<p>خروجٌ طوعيّ</p>@endif
            <div class="se-act">
                @if ($isOwner && ! $ses->revoked && ! $ses->mine)
                    <form method="POST" action="{{ route('security.session.revoke', $ses->id) }}"
                          data-confirm="إنهاء هذه الجلسة؟ يخرج الجهاز عند أول طلب، ورمز «تذكّرني» يُدوَّر.">
                        @csrf<button class="btn ghost xs dn">أنهِ الجلسة</button>
                    </form>
                @endif
                @if ($isOwner && $ses->user_id)
                    {{-- بابُ «إنهاء الباقي» (§18): كلُّ جلسات صاحب هذا الصفّ عدا جلسة المنفّذ — بتصعيدِ هويةٍ داخل الفعل --}}
                    <form method="POST" action="{{ route('security.user.revokeothers', $ses->user_id) }}"
                          data-confirm="إنهاء كل جلسات «{{ $ses->uname ?? 'هذا المستخدم' }}» عدا جلستك الحالية؟">
                        @csrf<button class="btn ghost xs">أنهِ الباقي</button>
                    </form>
                @endif
            </div>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => ($u !== '' || $fip !== '' || $state !== '') ? 'لا جلسات بهذه التصفية في المدى المحدَّد' : 'لا جلسات في هذا المدى — جرّب مدىً أوسع'])</li>
    @endforelse
</ul>
""")
# ─── الأجهزة ───
w('devices.blade.php',head('ثقة الأجهزة','📱 ثقة الأجهزة','كلُّ جهازٍ عُرف لمستخدم: معلّقٌ حتى يُراجَع، أو موثوق، أو مُبطَلٌ يبقى ظاهراً. بلا أيّ بصمةٍ غازية','ثقة الأجهزة',"""<a class="btn ghost sm" href="{{ route('security.sessions') }}">🖥️ مركز الجلسات</a>""")+r"""
{{-- العدّادُ هو المرشِّح: كلُّ حالةِ ثقةٍ بعددها --}}
<nav class="se-tabs" aria-label="حالات الثقة">
    @foreach (['' => ['الكل', null, ''], 'known' => ['موثوقة', $kpi['known'], 'ok'], 'new' => ['معلّقة', $kpi['new'], 'wn'], 'suspicious' => ['مشبوهة', $kpi['suspicious'], 'bad'], 'revoked' => ['مُبطَلة', $kpi['revoked'], 'off']] as $devK => [$devL, $devN, $devC])
        <a class="{{ $devC }}" href="{{ route('security.devices', $devK === '' ? [] : ['t' => $devK]) }}" @if ($t === $devK) aria-current="page" @endif @if ($devK === 'suspicious') title="معلّقةٌ آخرُ عنوانها غيرُ مألوفٍ لصاحبها في ذاكرة العناوين" @endif>@if ($devN !== null)<b>{{ $devN }}</b>@endif{{ $devL }}</a>
    @endforeach
</nav>
@include('security.parts.devices_table')
{{ $rows->links('partials.pagination') }}
<p class="se-foot">التوثيقُ والإبطالُ بيد المستخدم نفسِه من «أمني». هذه مراجعةٌ للعرض.</p>
@endsection
""")
w('parts/devices_table.blade.php',r"""
{{-- (WP-4.4) رفُّ ثقة الأجهزة — يتوقع: $rows (مُرقَّماً)، $emailMode، $ipMasked،
     $isOwner، $t. المحذوفُ ناعماً (المُبطَل) يُعرض بوسمه، و«مريب» وسمٌ مشتقٌّ من
     ذاكرة user_ips لا من بصمةٍ جديدة. لا يُعرض cookie_hash أبداً — سرُّ هويةٍ. --}}
<ul class="se-shelf big">
    @forelse ($rows as $dev)
        <li class="{{ $dev->revokedState ? 'off' : '' }}">
            @include('security.parts.dev', ['ua' => $dev->label . ' ' . $dev->platform, 'st' => $dev->revokedState ? 'off' : ($dev->trust === 'موثوق' ? 'ok' : 'wait')])
            <b>{{ $dev->uname ?? '—' }}</b>
            @if ($emailMode !== 'hide' && $dev->uemail)<bdi class="mono se-ml">{{ $emailMode === 'mask' ? \App\Support\Security\SecurityFindings::maskPII($dev->uemail) : $dev->uemail }}</bdi>@endif
            <span class="se-st">{{ $dev->revokedState ? 'مُبطَل' : ($dev->trust === 'موثوق' ? 'موثوق' : 'معلّق') }}@if ($dev->suspicious) <em class="wn" title="معلّقٌ آخرُ عنوانه غيرُ مألوفٍ لصاحبه">مريب</em>@endif</span>
            <p>{{ $dev->label ?: '—' }}@if ($dev->platform)<br>{{ $dev->platform }}@endif<br>
                @if ($ipMasked)‹عنوان محجوب›
                @else<bdi class="mono ltr">{{ $dev->first_ip ?: '—' }}</bdi>@if ($dev->last_ip && $dev->last_ip !== $dev->first_ip) ← <bdi class="mono ltr">{{ $dev->last_ip }}</bdi>@endif @endif</p>
            <p>أول ظهور {{ $dev->first_seen_at ? \Illuminate\Support\Carbon::parse($dev->first_seen_at)->diffForHumans() : '—' }}<br>آخر ظهور {{ $dev->last_seen_at ? \Illuminate\Support\Carbon::parse($dev->last_seen_at)->diffForHumans() : '—' }}</p>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => $t !== '' ? 'لا أجهزة في هذه الفئة' : 'لا أجهزة مسجَّلة بعد — تُنشأ صفوفُها مع الدخول'])</li>
    @endforelse
</ul>
""")
# ─── العناوين ───
s=open('ips.blade.php').read()
s=s.replace('<div class="crow" style="gap:8px">','<div class="se-hd">').replace("""@include('partials.cc.kpis', ['items' => [""","""<div class="se-kp">@include('partials.cc.kpis', ['items' => [""").replace("""'tone' => $kpi['denials'] ? 'wn' : 'ok'],
]])""","""'tone' => $kpi['denials'] ? 'wn' : 'ok'],
]])</div>""").replace("""<div class="card">
    <div class="crow" style="justify-content:space-between;flex-wrap:wrap;gap:8px">
        <h3 style="margin:0">🧾 العناوين <span class="sub">(أوّلُ الظهور تقريبيٌّ من سجلّ التدقيق)</span></h3>""","""<div class="se-tools">
        <h3>سجلُّ البوابة <small>أوّلُ الظهور تقريبيٌّ من سجلّ التدقيق</small></h3>""").replace("links('partials.pagination') }}\n</div>","links('partials.pagination') }}")
w('ips.blade.php',s)
w('parts/ips_table.blade.php',r"""
{{-- (WP-4.4) سجلُّ بوابة العناوين — يتوقع: $rows (مُرقَّماً)، $ipMasked، $isOwner.
     العنوانُ لغير المالك مطموسٌ (critic #9) وبلا رابطِ تفصيلٍ يحمل العنوانَ نفسَه.
     وفاصلُ التعادل في الفرز العنوانُ الفريد — ترتيبٌ حتميّ. --}}
@include('security.parts.sortbar', ['cols' => ['last' => 'آخر ظهور', 'success' => 'دخول ناجح', 'fails' => 'دخول فاشل', 'denials' => 'مرفوض'], 'default' => 'last'])
<ul class="se-gate">
    @forelse ($rows as $ipr)
        @php $all = max(1, (int) $ipr->success + (int) $ipr->fails + (int) $ipr->denials); @endphp
        <li class="{{ $ipr->label['tone'] }}">
            <div class="se-ip">@if ($ipMasked)<b>‹عنوان محجوب›</b>@else<a href="{{ route('security.ip', $ipr->ip) }}"><bdi class="mono ltr">{{ $ipr->ip }}</bdi></a>@endif
                <span>{{ $ipr->label['label'] }}</span></div>
            <div class="se-flow"><i aria-hidden="true"><s class="ok" style="flex:{{ (int) $ipr->success }}"></s><s class="wn" style="flex:{{ (int) $ipr->fails }}"></s><s class="bad" style="flex:{{ (int) $ipr->denials }}"></s></i>
                <p><span class="ok"><b>{{ (int) $ipr->success }}</b> دخل</span><span class="wn"><b>{{ (int) $ipr->fails }}</b> فشل@if ((int) $ipr->fail_targets) على {{ (int) $ipr->fail_targets }} حساباً@endif</span><span class="bad"><b>{{ (int) $ipr->denials }}</b> رُدّ</span></p></div>
            <p class="se-when">@if ((int) $ipr->users){{ (int) $ipr->users }} مستخدم<br>@endif آخر ظهور {{ $ipr->last_seen ? \Illuminate\Support\Carbon::parse($ipr->last_seen)->diffForHumans() : '—' }}<br><small>أول ظهور {{ $ipr->first_seen ? \Illuminate\Support\Carbon::parse($ipr->first_seen)->diffForHumans() : '—' }} تقريباً</small></p>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا أثرَ لعناوينَ في هذا المدى — جرّب مدىً أوسع'])</li>
    @endforelse
</ul>
""".replace("        @php $all = max(1, (int) $ipr->success + (int) $ipr->fails + (int) $ipr->denials); @endphp\n",""))
# ─── عنوان ───
s=open('ip.blade.php').read()
i=s.index("    <div class=\"card\" style=\"margin-bottom:12px\">\n        <h3>👥 مستخدمون");
s=s[:i]+r"""    <div class="se-duo">
        <section class="se-sec"><header><h3>من يدخل منه <small>من ذاكرة العناوين</small></h3></header>
            <ol class="se-mini">
                @forelse ($known as $ipk)
                    <li><b>{{ $ipk->uname ?? '—' }}</b> {{ (int) $ipk->hits }} دخولاً
                        <span>@if ($emailMode !== 'hide' && $ipk->uemail)<bdi class="mono">{{ $emailMode === 'mask' ? \App\Support\Security\SecurityFindings::maskPII($ipk->uemail) : $ipk->uemail }}</bdi> · @endif أول ظهور {{ $ipk->first_seen_at ? \Illuminate\Support\Carbon::parse($ipk->first_seen_at)->diffForHumans() : '—' }} · آخر ظهور {{ $ipk->last_seen_at ? \Illuminate\Support\Carbon::parse($ipk->last_seen_at)->diffForHumans() : '—' }}</span></li>
                @empty<li class="se-calm">لا مستخدمَ معروفاً من هذا العنوان</li>@endforelse
            </ol></section>
        <section class="se-sec"><header><h3>ما رُدّ منه</h3></header>
            <ol class="se-mini">
                @forelse ($denials as $ipd)
                    <li><b>{{ $ipd->kind }}</b> <bdi class="mono ltr">{{ $ipd->method }} {{ $ipd->path }}</bdi><span>{{ \Illuminate\Support\Carbon::parse($ipd->created_at)->diffForHumans() }}</span></li>
                @empty<li class="se-calm">لا محاولاتِ وصولٍ مرفوضة من هذا العنوان</li>@endforelse
            </ol></section>
    </div>
    <section class="se-sec"><header><h3>أحدث أثره في التدقيق</h3></header>
        <ol class="se-log">
            @forelse ($trail as $ipt)
                <li><time>{{ \Illuminate\Support\Carbon::parse($ipt->created_at)->diffForHumans() }}</time><span><b>{{ $ipt->action }}</b> {{ $ipt->name ?: '—' }}</span></li>
            @empty<li class="se-calm">لا قيدَ تدقيقٍ بهذا العنوان</li>@endforelse
        </ol></section>
@endif
@endsection
"""
s=s.replace("""    <div class="card">
        @include('partials.empty', ['icon' => '🌫️',
                 'text'""","""    <div class="se-sec">
        @include('partials.empty', ['text'""").replace("    @include('partials.cc.kpis', ['items' => [","    <div class=\"se-kp\">@include('partials.cc.kpis', ['items' => [").replace("""'sub' => 'من أقدم قيد تدقيقٍ يحمل العنوان'],
    ]])""","""'sub' => 'من أقدم قيد تدقيقٍ يحمل العنوان'],
    ]])</div>""")
w('ip.blade.php',s)
# ─── خطر الهوية ───
s=open('identity.blade.php').read()
s=s.replace("@include('partials.cc.kpis', ['items' => [","<div class=\"se-kp\">@include('partials.cc.kpis', ['items' => [").replace("افتح المراجعة'],\n]])","افتح المراجعة'],\n]])</div>").replace("""<div class="card">
    <h3>🧮 الحسابات بالدرجة <span class="sub">(الأعلى خطراً أولاً — والعواملُ تفسّر كلَّ درجة)</span></h3>
""","").replace("links('partials.pagination') }}\n</div>","links('partials.pagination') }}")
w('identity.blade.php',s)
w('parts/identity_table.blade.php',r"""
{{-- (WP-4.3) سلّمُ خطر الهويّة — يتوقع: $rows (مُرقَّماً)، $emailMode (''|mask|hide)،
     $isOwner. البريدُ لغير المالك مطموسٌ إلزاماً (critic #9)، والعناوينُ الشبكية
     لا تُعرض أصلاً — أعدادٌ لا قيم. الأفعالُ (فتحٌ/إنهاءُ جلسات/إيقافٌ من الملف)
     للمالك وحدَه ولا شيءَ منها تلقائيّ. الشريطُ مقطَّعٌ بنقاطِ العوامل نفسِها. --}}
@include('security.parts.sortbar', ['cols' => ['score' => 'الدرجة', 'name' => 'الحساب', 'login' => 'آخر دخول', 'failed' => 'فشل الدخول'], 'default' => 'score'])
<ol class="se-lad">
    @forelse ($rows as $ir)
        <li class="{{ $ir['tone'] }}">
            <div class="se-sc"><b>{{ $ir['score'] }}</b><span>{{ $ir['band'] }}</span></div>
            <div class="se-id"><b>{{ $ir['name'] }}</b>@if ($ir['is_owner'])<em>مالك</em>@endif
                @if ($emailMode !== 'hide')<bdi class="mono">{{ $emailMode === 'mask' ? \App\Support\Security\SecurityFindings::maskPII($ir['email']) : $ir['email'] }}</bdi>@endif
                <span>{{ $ir['role'] }}</span></div>
            <div class="se-why">
                @if ($ir['factors'])
                    <i aria-hidden="true">@foreach ($ir['factors'] as $irX)@if ($irX['points'] > 0)<s style="flex:{{ $irX['points'] }}"></s>@endif @endforeach</i>
                    <details><summary>{{ count($ir['factors']) }} {{ count($ir['factors']) > 2 && count($ir['factors']) < 11 ? 'عوامل' : 'عاملاً' }}</summary><ul>@foreach ($ir['factors'] as $irX)<li><bdi class="mono ltr">{{ $irX['points'] > 0 ? '+' : '' }}{{ $irX['points'] }}</bdi> {{ $irX['label'] }}</li>@endforeach</ul></details>
                @else<span>لا عوامل — حسابٌ هادئ</span>@endif
                @if ($ir['risky_flags'])<p>{{ implode('، ', $ir['risky_flags']) }}</p>@endif
            </div>
            <div class="se-when">
                @if ($ir['twofa'])بخطوتين@else<b title="بلا مصادقة بخطوتين">بلا 2FA</b>@endif @if ($ir['passkeys'])<span title="مفاتيح مرور WebAuthn">، {{ $ir['passkeys'] }} مفتاح مرور</span>@endif
                <br>{{ $ir['last_login_at'] ? 'دخل ' . $ir['last_login_at']->diffForHumans() : 'لم يدخل قط' }}@if ($ir['idle_tier']) (+{{ $ir['idle_tier'] }})@endif
                @if ($ir['failed30'])<br>{{ $ir['failed30'] }} فشل في ٣٠ يوماً@endif</div>
            @if ($isOwner)
                <div class="se-act">
                    <a class="btn ghost xs" href="{{ route('users.edit', $ir['id']) }}" title="الفتحُ والإيقافُ وتفعيل 2FA — كلُّها من ملف المستخدم">👤 الملف</a>
                    @if ($ir['live'])
                        <form method="POST" action="{{ route('security.user.revoke', $ir['id']) }}"
                              data-confirm="إنهاء كل جلسات «{{ $ir['name'] }}»؟">
                            @csrf<button class="btn ghost xs">🔌 أنهِ جلساته ({{ $ir['live'] }})</button>
                        </form>
                    @endif
                </div>
            @endif
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا حساباتَ في نطاقك — الخريطةُ تُحسب من المستخدمين النشطين'])</li>
    @endforelse
</ol>
""")
# ─── الامتيازات ───
s=open('privileged.blade.php').read()
a=s.index("@include('partials.cc.kpis'");b=s.index('            @switch($cat)');c=s.index('        </span>\n    </h3>')
sw=s[b:c]
s=s[:a]+r"""<div class="se-rev">
<nav aria-label="فئات المراجعة">
    @foreach (\App\Support\Security\IdentityRisk::CATEGORIES as $k => $c)
        <a href="{{ route('security.privileged', ['cat' => $k]) }}" @if ($cat === $k) aria-current="page" @endif class="{{ $k === 'no_mfa' && count($cats[$k] ?? []) ? 'bad' : '' }}"><b>{{ count($cats[$k] ?? []) }}</b>{{ $c[1] }}</a>
    @endforeach
</nav>
<section>
    <h3>{{ \App\Support\Security\IdentityRisk::CATEGORIES[$cat][1] }}</h3>
    <p class="se-foot">
"""+sw+r"""    </p>
    @if ($cat === 'changed')
        @include('security.parts.priv_changes')
    @else
        @include('security.parts.priv_users')
    @endif
    {{ $rows->links('partials.pagination') }}
</section>
</div>
@endsection
"""
w('privileged.blade.php',s)
w('parts/priv_changes.blade.php',r"""
{{-- (WP-4.3) صلاحياتٌ تغيّرت مؤخّراً — قيودُ التدقيق على roles/users في ٣٠ يوماً.
     يتوقع: $rows (مُرقَّماً من صفوف audits)، $emailMode. النصوصُ لغير المالك تمرّ
     بالطمس (critic #9) — فقيدُ تدقيقٍ قد يحمل بريداً أو عنواناً في اسمه. --}}
<ol class="se-log">
    @forelse ($rows as $pc)
        @php $pcMask = fn ($s) => $emailMode === '' ? (string) $s : \App\Support\Security\SecurityFindings::maskPII((string) $s); @endphp
        <li><time>{{ \Illuminate\Support\Carbon::parse($pc->created_at)->diffForHumans() }}</time>
            <span><b>{{ $pcMask($pc->action) }}</b> {{ $pcMask($pc->name) ?: '—' }}</span>
            <span>{{ $pc->module === 'roles' ? 'الأدوار' : 'المستخدمون' }}</span><span>{{ $pcMask($pc->actor) ?: 'النظام' }}</span></li>
    @empty
        <li class="se-calm">لا تغييرَ على الأدوار أو المستخدمين في آخر ٣٠ يوماً</li>
    @endforelse
</ol>
""")
s=open('parts/priv_users.blade.php').read()
act=s[s.index("                    @if ($isOwner)"):s.index("                </td>\n            </tr>\n        @empty")]
act=act.replace(' style="display:inline"','')
w('parts/priv_users.blade.php',r"""
{{-- (WP-4.3) فئةٌ من فئات مراجعة الامتيازات — يتوقع: $rows (مُرقَّماً)، $cat،
     $findings (نتائجُ twofa_priv الحيّة بمفتاح المستخدم)، $emailMode، $isOwner.
     الإقرارُ عبر سكّة security_findings الواحدة (ق٤)؛ والإيقافُ من ملف المستخدم
     القائم (لا آليّةَ تعطيلٍ جديدة) — ولا شيءَ يُسحب تلقائياً. --}}
<ol class="se-lad">
    @forelse ($rows as $pv)
        <li class="{{ $pv['tone'] }}">
            <div class="se-sc" title="درجةُ خطر الهويّة"><b>{{ $pv['score'] }}</b><span>{{ $pv['band'] }}</span></div>
            <div class="se-id"><b>{{ $pv['name'] }}</b>@if ($pv['is_owner'])<em>مالك</em>@endif
                @if ($emailMode !== 'hide')<bdi class="mono">{{ $emailMode === 'mask' ? \App\Support\Security\SecurityFindings::maskPII($pv['email']) : $pv['email'] }}</bdi>@endif
                <span>{{ $pv['role'] }}، {{ ['all' => 'كل الشركات', 'company' => 'شركةٌ واحدة', 'proj' => 'مشروعٌ واحد', 'client' => 'عميلٌ واحد'][$pv['scope']] ?? $pv['scope'] }}{{ $pv['wide'] ? ' · بلا حصرِ شركات' : '' }}</span></div>
            <div class="se-why">
                @if ($pv['risky_flags'])<p>{{ implode('، ', $pv['risky_flags']) }}</p>@endif
                @if ($cat === 'unused' && ! empty($pv['unused_mods']))
                    <p>لم يستعمل ({{ count($pv['unused_mods']) }}): {{ implode('، ', array_slice($pv['unused_mods'], 0, 6)) }}{{ count($pv['unused_mods']) > 6 ? ' +' . (count($pv['unused_mods']) - 6) : '' }}</p>
                @endif
                @if ($pvFind = $findings[$pv['id']] ?? null)
                    <span class="bdg {{ ['open' => 'bad', 'acknowledged' => 'wn', 'resolved' => 'ok', 'ignored' => 'g'][$pvFind->status] ?? 'g' }}"
                          title="نتيجةٌ أمنية على سكّة الإقرار الواحدة">{{ \App\Support\Security\SecurityFindings::STATUSES[$pvFind->status] ?? $pvFind->status }}</span>
                @endif</div>
            <div class="se-when">@if ($pv['twofa'])بخطوتين@else<b>بلا 2FA</b>@endif<br>{{ $pv['last_login_at'] ? 'دخل ' . $pv['last_login_at']->diffForHumans() : 'لم يدخل قط' }}@if ($pv['idle_tier']) (+{{ $pv['idle_tier'] }})@endif</div>
            <div class="se-act">
"""+act+r"""            </div>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا أحدَ في هذه الفئة ضمن نطاقك — لا شيءَ يستدعي المراجعة'])</li>
    @endforelse
</ol>
""")
# ─── الأسرار ───
s=open('secrets.blade.php').read()
a=s.index("@include('partials.cc.kpis'")
s=s[:a].replace('<div class="crow" style="margin-top:0">','<div class="se-hd">')+r"""<p class="se-sum"><b>{{ $staleCount }}</b> من {{ $rows->total() }} سرّاً تجاوز {{ $staleDays }} يوماً بلا تدوير{{ $staleCount ? '' : ' — كلُّها ضمن الحدّ' }}. <small>العمرُ من آخر تدوير، ومن لم يُدوَّر قطُّ فمن إنشائه.</small></p>
@include('security.parts.secrets_table')
{{ $rows->links('partials.pagination') }}
@endsection
"""
w('secrets.blade.php',s)
w('parts/secrets_table.blade.php',r"""
{{-- (WP-4.5) أعمارُ الأسرار — يتوقع: $rows (مُرقَّماً، وفي كل صفٍّ usage/rotatedRef/stale) و$staleDays.
     **لا قيمةَ ولا بصمة**: المتحكّمُ لا يقرأ secret_cipher من القاعدة أصلاً،
     والاستعمالُ من قيود «عرض حساس» في التدقيق (audits module/record_id). --}}
@include('security.parts.sortbar', ['cols' => ['title' => 'السرّ', 'type' => 'النوع'], 'default' => ''])
<ul class="se-ages">
    @forelse ($rows as $sec)
        @php $age = (int) abs(\Illuminate\Support\Carbon::parse($sec->rotatedRef)->diffInDays(now())); @endphp
        <li class="{{ $sec->stale ? 'wn' : 'ok' }}">
            <div class="se-id"><a href="{{ route('m.show', ['vault', $sec->id]) }}">{{ \Illuminate\Support\Str::limit($sec->title, 40) }}</a>@if ($sec->archived)<em>مؤرشف</em>@endif
                <span>{{ $sec->type ?: '—' }}، أنشأه {{ $sec->uname ?? '—' }}</span></div>
            {{-- العلامةُ عند منتصف المسار هي العتبة: ما تجاوزها بائت --}}
            <div class="se-age" title="من آخر تدويرٍ فعليّ — أو من الإنشاء لمن لم يُدوَّر"><i aria-hidden="true"><s style="width:{{ min(100, round($age / max(1, 2 * ($staleDays ?? 90)) * 100)) }}%"></s></i>
                <b>{{ \Illuminate\Support\Carbon::parse($sec->rotatedRef)->diffForHumans(null, true) }}</b>
                <span>{{ $sec->stale ? 'بائت' : 'سليم' }}</span></div>
            <p class="se-when">@if ($sec->rotated_at)دُوِّر {{ \Illuminate\Support\Carbon::parse($sec->rotated_at)->diffForHumans() }}@else<span title="أُنشئ قبل عمود الختم أو لم تتغيّر قيمتُه منذ الإنشاء">لم يُدوَّر قط</span>@endif<br>{{ $sec->usage }} كشفة</p>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا أسرار في الخزنة بعد'])</li>
    @endforelse
</ul>
""")
# ─── الرموز ───
s=open('tokens.blade.php').read()
s=s.replace("""<div class="card">
    <h3 style="margin:0 0 8px">🧾 المفاتيح <span class="sub">(بترتيبٍ ثابتٍ عبر الصفحات — والفرزُ من رؤوس الجدول)</span></h3>
""","").replace("links('partials.pagination') }}\n</div>","links('partials.pagination') }}").replace("@include('partials.cc.kpis', ['items' => [","<div class=\"se-kp\">@include('partials.cc.kpis', ['items' => [").replace("""لم يُفعّل المصادقة الثنائية'],
]])""","""لم يُفعّل المصادقة الثنائية'],
]])</div>""").replace('class="flash wn" style="position:static;margin-bottom:12px"','class="se-warn"').replace('class="flash" style="position:static;margin-bottom:12px"','class="se-warn"')
w('tokens.blade.php',s)
w('parts/tokens_table.blade.php',r"""
{{-- (WP-4.5) مفاتيحُ API تذاكرَ — يتوقع: $rows (مُرقَّماً ومُصنَّفاً بحقلَي status/full).
     **لا قيمةَ رمزٍ ولا بصمتَه هنا أبداً** — المتحكّمُ لا يقرأ token_hash أصلاً.
     الحالةُ من التصنيف الواحد ApiTokens::STATUSES، والأفعالُ إبطالٌ فقط (ق٧). --}}
@include('security.parts.sortbar', ['cols' => ['name' => 'المفتاح', 'created' => 'سُكّ', 'expires' => 'ينتهي', 'used' => 'آخر استعمال'], 'default' => 'created'])
<ul class="se-tix">
    @forelse ($rows as $tok)
        @php [$tokLabel, $tokTone] = \App\Support\Security\ApiTokens::STATUSES[$tok->status] ?? [$tok->status, 'g']; @endphp
        <li class="{{ $tokTone }} {{ $tok->revoked_at ? 'off' : '' }}">
            <header><b>{{ $tok->name }}</b><span class="bdg {{ $tokTone }}">{{ $tokLabel }}</span></header>
            <p>لـ{{ $tok->uname ?? 'مستخدم محذوف' }}@if ($tok->privileged)، <b title="صاحبُه مالكٌ أو حاملُ رايةٍ خطرة">مميَّز</b>@endif،
                @if ($tok->owner2fa)<span title="صاحبُه فعّل المصادقة الثنائية">بثنائيّة</span>@else<b title="يتوقّف لو أُشترطت الثنائيّة على مفاتيح API">بلا ثنائيّة</b>@endif</p>
            <p class="se-scp">@if ($tok->full)<b title="null أو * = كلُّ صلاحيات صاحبه">كامل الصلاحيات</b>@else<bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($tok->scopes, 60) }}</bdi>@endif
                @if ($tok->allowed_ips)<span title="محصورٌ بعناوين شبكةٍ محددة">، مقيَّد العناوين</span>@endif</p>
            <dl><div><dt>سُكّ</dt><dd title="{{ $tok->created_at }}">{{ \Illuminate\Support\Carbon::parse($tok->created_at)->diffForHumans() }}</dd></div>
                <div><dt>آخر استعمال</dt><dd>{{ $tok->last_used_at ? \Illuminate\Support\Carbon::parse($tok->last_used_at)->diffForHumans() : 'لم يُستعمل قط' }}@if ($tok->last_ip)<bdi class="mono ltr">{{ $tok->last_ip }}</bdi>@endif</dd></div>
                <div><dt>{{ $tok->revoked_at ? 'أُبطل' : 'ينتهي' }}</dt><dd>{{ $tok->revoked_at ? \Illuminate\Support\Carbon::parse($tok->revoked_at)->diffForHumans() : ($tok->expires_at ? \Illuminate\Support\Carbon::parse($tok->expires_at)->diffForHumans() : 'لا ينتهي') }}</dd></div></dl>
            @unless ($tok->revoked_at)
                <form method="POST" action="{{ route('security.token.revoke', $tok->id) }}"
                      data-confirm="إبطال «{{ $tok->name }}»؟ يُرفض فوراً على سطح API ولا رجعة — صاحبُه يسكّ بديلاً من ملفه.">
                    @csrf<button class="btn ghost xs dn">أبطِل</button>
                </form>
            @endunless
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا مفاتيح API بعد — تُسكّ من الملف الشخصي لكل مستخدم'])</li>
    @endforelse
</ul>
""")
# ─── النتائج ───
s=open('findings.blade.php').read()
s=s.replace("@include('partials.cc.kpis', ['items' => [","<div class=\"se-kp\">@include('partials.cc.kpis', ['items' => [").replace("'من آخر لقطة يومية (23:40)'],\n]])","'من آخر لقطة يومية (23:40)'],\n]])</div>")
s=s.replace("""<div class="card" style="margin-bottom:12px">
    <div class="crow" style="justify-content:space-between;flex-wrap:wrap;gap:8px">
        <h3 style="margin:0">📈 اتجاه الوضعية <span class="sub">(نسبة الفحوص السليمة ٪)</span></h3>
        <div class="crow" style="gap:6px">""","""<section class="se-sec">
    <header>
        <h3>اتجاه الوضعية <small>نسبة الفحوص السليمة ٪</small></h3>
        <div class="se-hd">""").replace("""        </div>
    </div>
    <div style="margin-top:8px">
        @include('partials.cc.trend'""","""        </div>
    </header>
    <div>
        @include('partials.cc.trend'""").replace("""صفرٌ مُختلَق'])
    </div>
</div>""","""صفرٌ مُختلَق'])
    </div>
</section>""").replace('class="btn ghost xs" @if ($days === $sfD) style="border-color:var(--p);color:var(--p)" aria-current','class="btn xs {{ $days === $sfD ? \'p\' : \'ghost\' }}" @if ($days === $sfD) aria-current')
s=s.replace("""<div class="card">
    <div class="crow" style="justify-content:space-between;flex-wrap:wrap;gap:8px">
        <h3 style="margin:0">🧾 النتائج</h3>
        <form method="GET" class="crow" style="gap:6px;flex-wrap:wrap">""","""<div class="se-tools">
        <h3>النتائج <small>الأحدثُ رصداً أولاً، والعنوانُ يفتح الدليل</small></h3>
        <form method="GET" class="se-flt">""")
a=s.index('    <div class="sub" style="margin:4px 0 10px">العنوانُ')
s=s[:a]+r"""    <ol class="se-fnd">
        @forelse ($rows as $sfF)
            @php $sfN = (int) ((json_decode((string) $sfF->evidence, true) ?: [])['n'] ?? 0); @endphp
            <li class="{{ \App\Support\Platform\Severity::tone($sfF->severity) }} {{ $sfF->status === 'resolved' ? 'off' : '' }}">
                <span class="se-sv">{{ \App\Support\Platform\Severity::label($sfF->severity) }}</span>
                <div><a href="{{ route('security.finding', $sfF->id) }}">{{ $sfF->title }}</a>@if ($sfN > 1) <em title="عدد مرات الرصد">×{{ $sfN }}</em>@endif
                    <p>{{ $sfF->description }}</p>
                    @if ($sfF->remediation)<p class="se-do"><b>العلاج:</b> {{ $sfF->remediation }}</p>@endif</div>
                <div class="se-act"><b>{{ \App\Support\Security\SecurityFindings::STATUSES[$sfF->status] ?? $sfF->status }}</b><small>{{ \Illuminate\Support\Carbon::parse($sfF->last_seen_at)->diffForHumans() }}</small>
                    @if (! empty($isOwner))@include('security.parts.finding_actions', ['f' => $sfF])@endif</div>
            </li>
        @empty
            <li class="se-none">@include('partials.empty', ['text' => ($st !== '' || $sev !== '') ? 'لا نتائج بهذا التصفية' : 'لا نتائج مرصودة بعد — تُكتب مع أول لقطةٍ يومية أو تسوية'])</li>
        @endforelse
    </ol>
    {{ $rows->links('partials.pagination') }}
@endsection
"""
s=s.replace("""        </form>
    </div>
    <ol""","""        </form>
    </div>
    <ol""")
w('findings.blade.php',s)
s=open('parts/finding_actions.blade.php').read().replace(' style="display:inline"','');w('parts/finding_actions.blade.php',s)
s=open('finding.blade.php').read()
a=s.index('<div class="card" style="margin-bottom:12px">\n    <h3>لماذا تهمّ')
s=s[:a].replace('<div class="crow" style="gap:6px">@include','<div class="se-hd">@include')+r"""{{-- ملفُّ قضيةٍ: المشكلة ← علاجُها، ثم خطُّ عمرها، ثم الدليل --}}
<div class="se-case">
    <section><h3>لماذا تهمّ</h3><p>{{ $f->description ?: '—' }}</p></section>
    <section class="fix"><h3>العلاج</h3><p>{{ $f->remediation ?: 'لا توصيةَ مرفقة — الشرطُ يوثَّق ولا يُخترَع له علاج.' }}</p>
        @if (! empty($sfEv['url']))<a class="btn sm p" href="{{ $sfEv['url'] }}">اذهب لإصلاحه ←</a>@endif</section>
</div>
<ol class="se-life" aria-label="دورة الحياة">
    <li><b>أول رصد</b>{{ \Illuminate\Support\Carbon::parse($f->first_seen_at)->diffForHumans() }}</li>
    <li><b>آخر رصد</b>{{ \Illuminate\Support\Carbon::parse($f->last_seen_at)->diffForHumans() }}</li>
    <li class="{{ $f->acknowledged_at ? '' : 'wait' }}"><b>الإقرار</b>@if ($f->acknowledged_at){{ $ackBy ?: 'مستخدم محذوف' }} · {{ \Illuminate\Support\Carbon::parse($f->acknowledged_at)->diffForHumans() }}@else لم يُقرّ بها أحد بعد@endif</li>
    <li class="{{ $f->resolved_at ? 'ok' : 'wait' }}"><b>الحل</b>{{ $f->resolved_at ? \Illuminate\Support\Carbon::parse($f->resolved_at)->diffForHumans() : 'يُغلق حين يزول شرطُها في التسوية اليومية' }}</li>
</ol>
@if ($f->request_id)<p class="se-foot">معرّف الطلب <a href="{{ route('system.trace', $f->request_id) }}"><bdi class="mono ltr">{{ $f->request_id }}</bdi></a></p>@endif
<section class="se-sec"><header><h3>الدليل</h3></header>
    @if (! $sfEv)
        <p class="se-calm">لا دليلَ مرفقاً بهذه النتيجة</p>
    @else
        <dl class="se-ev">
            @foreach ($sfEv as $sfK => $sfV)
                <div><dt><bdi class="mono ltr">{{ $sfK }}</bdi></dt><dd>{{ is_scalar($sfV) || $sfV === null ? ($sfV ?? '—') : json_encode($sfV, JSON_UNESCAPED_UNICODE) }}</dd></div>
            @endforeach
        </dl>
    @endif
</section>
@endsection
"""
w('finding.blade.php',s)
# ─── حدث ───
s=open('event.blade.php').read()
a=s.index('<div class="kids">');b=s.index("{{-- (WP-6.2)")
s=s[:a]+r"""{{-- جملةُ الحدث: من ← ماذا ← من أين، ومعرّفُ الطلب يجمع أثرَ الطبقات في صفحة التتبّع --}}
<dl class="se-story">
    <div><dt>من</dt><dd><b>{{ $e['user'] ?? ($e['user_id'] ? 'مستخدم محذوف' : 'زائرٌ غير مستخدم') }}</b>
        @if ($emailMode !== 'hide' && ! empty($e['email']))<span>{{ $e['email'] }}</span>@endif</dd></div>
    <div><dt>ماذا</dt><dd><b>{{ $e['label'] }}</b>
        @if (! empty($e['name']))<span>{{ $e['name'] }}</span>@endif
        @if ($e['source'] === 'radar')<span>الطلب المرفوض <bdi class="mono ltr">{{ $e['method'] ?: '—' }} {{ $e['path'] ?: '' }}</bdi></span>@if (! empty($e['detail']))<span>سبب المنع: {{ $e['detail'] }}</span>@endif @endif
        @if ($modDef)<span>{{ $modDef['label'] ?? $e['module'] }}@if ($e['record_id'] && hub_can(auth()->user(), $e['module'], 'v')) · <a href="{{ route('m.show', [$e['module'], $e['record_id']]) }}">السجل المعنيّ ←</a>@endif</span>@endif</dd></div>
    <div><dt>من أين</dt><dd><b>@if (! $e['ip'])—@elseif ($ipMasked)‹عنوان محجوب›@else<a href="{{ route('security.ip', $e['ip']) }}"><bdi class="mono ltr">{{ $e['ip'] }}</bdi></a>@endif</b>
        @if (! empty($e['device']))<span><bdi>{{ $e['device'] }}</bdi></span>@endif</dd></div>
    <div><dt>متى</dt><dd><b>{{ \Illuminate\Support\Carbon::parse($e['at'])->diffForHumans() }}</b><span>{{ $e['at'] }}</span></dd></div>
    <div><dt>معرّف الطلب</dt><dd>@if (! empty($e['request_id']))<a href="{{ route('system.trace', $e['request_id']) }}" title="أثرُ الطلب عبر الطبقات"><bdi class="mono ltr">{{ $e['request_id'] }}</bdi></a>@else<span>— (قيدٌ أقدم من عمود المعرّف أو بلا طلب)</span>@endif</dd></div>
</dl>

<section class="se-sec"><header><h3>الحادثة المرتبطة</h3></header>
    @if ($incident)
        <p><a href="{{ route('m.show', ['incidents', $incident->id]) }}"><b>{{ $incident->title }}</b></a>
            @if ($incident->severity)<span class="bdg wn">{{ $incident->severity }}</span>@endif
            @if ($incident->status)<span class="bdg g">{{ $incident->status }}</span>@endif</p>
        <p class="se-foot">رُبطت بالمرجع الآليّ في ملاحظاتها أو بمعرّف الطلب نفسِه — التحقيقُ يتابع هناك.</p>
    @elseif ($createUrl)
        <p class="se-calm">لا حادثةَ مرتطبةً بهذا الحدث بعد — زرُّ «افتح حادثة» يفتح نموذجَ الوحدة معبّأً بالأدلّة، والحفظُ قرارُك</p>
    @else
        <p class="se-calm">لا حادثةَ مرتبطةً بهذا الحدث — وفتحُ الحوادث يتطلّب صلاحيةَ الإضافة على وحدة الحوادث</p>
    @endif
</section>

""".replace('مرتطبةً','مرتبطةً')+s[b:]
w('event.blade.php',s)
# ─── القواعد ───
s=open('blocks.blade.php').read()
a=s.index('<div class="card" style="margin-bottom:12px">\n    <h3 style="margin:0 0 10px">🧭')
s=s[:a]+r"""<div class="se-kp">@include('partials.cc.kpis', ['items' => [
    ['label' => 'حظرٌ حيّ', 'value' => $kpi['blocks'], 'tone' => $kpi['blocks'] ? 'wn' : 'ok'],
    ['label' => 'سماحٌ حيّ', 'value' => $kpi['allows']],
    ['label' => 'قواعد آليّة حيّة', 'value' => $kpi['auto'],
     'hint' => 'من سلّم التصعيد الآليّ (١٥ ← ٦٠ ← ١٤٤٠ دقيقة)'],
    ['label' => 'إصابات القواعد', 'value' => $kpi['hits'], 'hint' => 'كم طلباً صُدّ بقواعد الحظر'],
]])</div>

{{-- مساران إلى الداخل: الحافّةُ ثم التطبيق — والحافّةُ لا تُدّعى --}}
<ol class="se-path" aria-label="حالةُ الفرض الصادقة">
    <li class="{{ $edge['edge']['state'] === 'ready' ? 'ok' : 'wn' }}"><b>حظرُ حافّة الشبكة: {{ $edge['edge']['label'] }}</b><span>{{ $edge['edge']['why'] }}</span></li>
    <li class="ok"><b>حظرُ التطبيق: {{ $edge['app']['label'] }}</b><span>{{ $edge['app']['why'] }}</span></li>
</ol>

<form method="POST" action="{{ route('security.blocks.store') }}" class="se-rule">
    @csrf
    <h3>قاعدةٌ جديدة <small>تتطلب تأكيدَ الهوية، ويُرفض خادمياً ما يحبس آخرَ مالك</small></h3>
    <div class="se-mode">
        <label><input type="radio" name="mode" value="block" @checked(old('mode') !== 'allow')><span>⛔ حظر</span></label>
        <label><input type="radio" name="mode" value="allow" @checked(old('mode') === 'allow')><span>✅ سماح <small>يفوز أي حظر</small></span></label>
    </div>
    <label><span>العنوان أو الشبكة (CIDR)</span>
        <input class="inp mono ltr" name="ip" required maxlength="64" placeholder="203.0.113.7 أو 192.168.1.0/24" value="{{ old('ip', $prefill) }}"></label>
    <label><span>المدة بالدقائق (فارغة = دائمة)</span>
        <input class="inp mono ltr" name="minutes" type="number" min="1" max="527040" value="{{ old('minutes') }}"></label>
    <label><span>السبب</span>
        <input class="inp" name="reason" maxlength="400" value="{{ old('reason') }}" placeholder="لماذا؟ — يُختم في التدقيق"></label>
    <button class="btn p" type="submit">حفظ القاعدة</button>
</form>

<div class="se-tools"><h3>القواعد <small>الأحدثُ قراراً أولاً، والمنتهي والملغى أثرٌ لا يُفرَض</small></h3></div>
<ul class="se-rules">
    @forelse ($rows as $rule)
        @php
            $expired = $rule->expires_at !== null && ! $rule->expires_at->isFuture();
            $liveRow = $rule->revoked_at === null && ! $expired;
        @endphp
        <li class="{{ $rule->mode === 'block' ? 'bad' : 'ok' }} {{ $liveRow ? '' : 'off' }}">
            <div class="se-ip"><b>{{ $rule->mode === 'block' ? 'حظر' : 'سماح' }}</b> <bdi class="mono ltr">{{ $rule->ip }}</bdi>@if ($rule->is_cidr)<span>CIDR</span>@endif</div>
            <p><b>{{ $rule->revoked_at !== null ? 'مُلغاة' : ($expired ? 'منتهية' : 'حيّة') }}</b>، {{ $rule->expires_at === null ? 'دائمة' : 'حتى ' . $rule->expires_at->format('Y-m-d H:i') }}، {{ (int) $rule->hits }} إصابة
                <span>{{ $rule->reason ?: 'بلا سببٍ مكتوب' }}</span></p>
            <p class="se-when">{{ $rule->origin === 'auto' ? 'آليّ (درجة ' . $rule->escalation_level . ')' : 'يدويّ' }}<br>{{ $rule->author?->name ?? ($rule->origin === 'auto' ? 'النظام' : '—') }}</p>
            <div class="se-act">
                @if ($liveRow)
                    <form method="POST" action="{{ route('security.blocks.extend', $rule->id) }}">
                        @csrf
                        <input class="inp mono ltr" name="minutes" type="number" min="1" max="527040" value="60" aria-label="دقائق التمديد">
                        <button class="btn ghost xs" type="submit">⏳ تمديد</button>
                    </form>
                    <form method="POST" action="{{ route('security.blocks.revoke', $rule->id) }}"
                          data-confirm="إلغاء قاعدة {{ $rule->ip }}؟ يسري الأثرُ فوراً.">
                        @csrf
                        <button class="btn ghost xs" type="submit">♻️ إلغاء</button>
                    </form>
                @elseif ($rule->revoked_at !== null)
                    <small>أُلغيت {{ $rule->revoked_at->diffForHumans() }}{{ $rule->revoker?->name ? ' — ' . $rule->revoker->name : '' }}</small>
                @endif
            </div>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا قواعدَ بعد — الدفاعُ التكيّفي جاهزٌ وأولُ قاعدةٍ تسري فوراً'])</li>
    @endforelse
</ul>
{{ $rows->links('partials.pagination') }}
@endsection
"""
w('blocks.blade.php',s)
# ─── تأكيد الهوية ───
s=open('stepup.blade.php').read()
s=s.replace('<div class="hero">\n    <div>','<div class="se-lock">\n    <header>').replace("""دقائق</div>
    </div>
</div>

<div class="card" style="max-width:460px">""","""دقائق</div>
    </header>""").replace('<nav class="crumbs" aria-label="مسار التنقل"><span>الأمان</span><span aria-hidden="true">‹</span><b>تأكيد الهوية</b></nav>\n        <h2>🔐 أكّد','<i class="se-shk" aria-hidden="true"></i>\n        <h2>أكّد').replace(' style="margin-top:10px"','').replace('class="fld"','class="se-ans"').replace('<div class="sub" style="margin:12px 0 6px">أو</div>','<p class="se-or">أو</p>')
w('stepup.blade.php',s)
# ─── أمني ───
s=open('mine.blade.php').read()
a=s.index('<div class="card">');b=s.index("@if ((string) setting('auth.passkeys_on'");c=s.index("@include('partials.passkey_js')")
s=s[:a]+r"""<section class="se-risk {{ $risk['tone'] }}">
    <div><b>{{ $risk['score'] }}</b><span>{{ $risk['band'] }}</span></div>
    <div><h3>خطرُ جلستك الآن</h3>
        @if ($risk['factors'])
            <ul>@foreach ($risk['factors'] as $fac)<li><b>+{{ $fac['points'] }}</b> {{ $fac['label'] }}</li>@endforeach</ul>
        @else
            <p>لا عوامل خطرٍ على جلستك — جهازٌ وعنوانٌ معتادان في وقتٍ معتاد.</p>
        @endif
        <p class="se-foot">إشارةٌ للانتباه لا حكمٌ آليّ، ولا تُحدِّد حضورَك ولا تعاقبك.</p></div>
</section>

<section class="se-sec">
    <header><h3>أين حسابك مفتوح</h3>
        <form method="POST" action="{{ route('mysec.session.others') }}">
            @csrf<button class="btn ghost sm" data-confirm="إنهاء كل جلساتك الأخرى؟ جلستُك الحالية تبقى.">إنهاء الجلسات الأخرى</button>
        </form></header>
    <ul class="se-shelf big">
        @forelse ($sessions as $s)
            <li class="{{ $s->revoked ? 'off' : '' }} {{ $s->mine ? 'me' : '' }}">
                @include('security.parts.dev', ['ua' => $s->device, 'st' => $s->revoked ? 'off' : (($s->live || $s->mine) ? 'live' : 'idle')])
                <b title="{{ $s->device }}">{{ \App\Support\Security\Devices::describe((string) $s->device)[0] }}</b>
                <span class="se-st">{{ $s->mine ? 'هذه الجلسة' : ($s->revoked ? 'مُنهاة' : ($s->live ? 'حيّة' : 'خاملة')) }}</span>
                <p><bdi class="mono ltr">{{ $s->ip ?: '—' }}</bdi><br>بدأت {{ $s->started_at ? \Illuminate\Support\Carbon::parse($s->started_at)->format('Y-m-d H:i') : '—' }}<br>آخر نشاط {{ $s->last_seen_at ? \Illuminate\Support\Carbon::parse($s->last_seen_at)->diffForHumans() : '—' }}</p>
                @unless ($s->mine || $s->revoked)
                    <form method="POST" action="{{ route('mysec.session.revoke', $s->id) }}">
                        @csrf<button class="btn ghost xs dn" data-confirm="إنهاء هذه الجلسة؟">إنهاء</button>
                    </form>
                @endunless
            </li>
        @empty
            <li class="se-none">لا جلسات مسجّلة</li>
        @endforelse
    </ul>
</section>

<section class="se-sec">
    <header><h3>أجهزتي المعروفة</h3><p>«موثوق» يخفّف الاحتكاك، «معلّق» رأيناه ولم تؤكّده، والإبطالُ يُنهي جلساتِه.</p></header>
    <ul class="se-shelf big">
        @forelse ($devices as $d)
            <li class="{{ $d->trust === 'مبطَل' ? 'off' : '' }}">
                @include('security.parts.dev', ['ua' => $d->label . ' ' . $d->platform, 'st' => $d->trust === 'مبطَل' ? 'off' : ($d->trust === 'موثوق' ? 'ok' : 'wait')])
                <b>{{ $d->label ?: 'جهاز' }}</b>
                <span class="se-st">{{ in_array($d->trust, ['موثوق', 'مبطَل'], true) ? $d->trust : 'معلّق' }}</span>
                <p><bdi class="mono ltr">{{ $d->last_ip ?: '—' }}</bdi><br>أول ظهور {{ optional($d->first_seen_at)->format('Y-m-d') ?: '—' }}<br>آخر ظهور {{ $d->last_seen_at ? $d->last_seen_at->diffForHumans() : '—' }}</p>
                <div class="se-act">
                    @if ($d->trust !== 'موثوق')
                        <form method="POST" action="{{ route('mysec.device.trust', $d->id) }}">
                            @csrf<button class="btn xs">توثيق</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('mysec.device.revoke', $d->id) }}">
                        @csrf<button class="btn ghost xs dn" data-confirm="إبطال هذا الجهاز وإنهاء جلساتِه؟">إبطال</button>
                    </form>
                </div>
            </li>
        @empty
            <li class="se-none">لا أجهزة معروفة بعد — يُسجَّل جهازُك عند أول دخول بعد هذا التحديث</li>
        @endforelse
    </ul>
</section>

@if ((string) setting('auth.passkeys_on', '1') === '1')
{{-- مفاتيح المرور (Passkeys): بصمة/وجه/مفتاح أمان — دخولٌ بلا كلمة سر ومقاومٌ للتصيّد --}}
<section class="se-sec">
    <header><h3>مفاتيح المرور (Passkeys)</h3><p>دخولٌ ببصمتك أو وجهك أو مفتاح أمانٍ ماديّ. المفتاحُ الخاصُّ لا يغادر جهازك أبداً.</p>
        <button class="btn p sm" type="button" id="pk-add">➕ إضافة مفتاح مرور</button></header>
    <ol class="se-mini">
        @forelse ($passkeys as $pk)
            <li><b>{{ $pk->label ?: 'مفتاح مرور' }}</b><span>{{ $pk->last_used_at ? 'استُخدم ' . $pk->last_used_at->diffForHumans() : 'لم يُستخدم بعد' }} · أُضيف {{ $pk->created_at?->format('Y-m-d') }}</span>
                <form method="POST" action="{{ route('passkey.destroy', $pk->id) }}" data-confirm="حذفُ مفتاح المرور «{{ $pk->label }}»؟">@csrf @method('DELETE')<button class="btn ghost xs dn">حذف</button></form></li>
        @empty
            <li class="se-calm">لا مفاتيحَ بعد — أضِف واحداً لتدخل بلا كلمة سر وتؤكّد هويتك بلمسة</li>
        @endforelse
    </ol>
</section>
"""+s[c:]
w('mine.blade.php',s)
