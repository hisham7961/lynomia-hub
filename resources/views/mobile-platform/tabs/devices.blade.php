@use('App\Support\Platform\Modules\FieldMask')
{{-- المستخدمون والأجهزة (§12–15): جلساتٌ وتنصيباتٌ بأعمدةٍ آمنة (لا تجزئةَ رمزٍ ولا رمزَ دفع)،
     تفتيشٌ وإبطالٌ عبر السكّة القائمة، وجهاز 360. مُصفَّحٌ ومُرشَّحٌ محترِمٌ للصلاحية. --}}
@php
    use Illuminate\Support\Str;
    $ssBadge = fn ($s) => \App\Support\Mobile\MobilePlatform::sessionStatus($s);
    $base = fn (array $q = []) => route('mobileplatform.index', array_merge(['tab' => 'devices'], $q));
    $dt = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('m-d H:i') : '—';
@endphp

@if (($view ?? '') === 'device')
    {{-- ═════ جهاز 360 ═════ --}}
    <div class="toolbar"><a class="btn ghost xs" href="{{ $base(['view' => 'installs']) }}">→ عودة للأجهزة</a></div>
    @if (empty($device))
        @include('partials.empty', ['text' => 'لا جهازَ بهذا المُعرّف (أو خارج الصلاحية)', 'icon' => '📵'])
    @else
        @php $inst = $device['inst']; @endphp
        <section class="tc-handset">
            <div class="tc-phone">
                <p><small>{{ strtoupper($inst->platform) }}</small><b>{{ $inst->device_model ?: 'جهاز' }}</b><small>{{ $inst->user?->name ?? '—' }}</small></p>
            </div>
            <div>
                <h3>{{ $inst->device_model ?: 'جهاز' }} — {{ strtoupper($inst->platform) }}</h3>
                <dl class="tc-srcs">
                    <div><dt>{{ $inst->user?->name ?? '—' }}</dt><dd>المستخدم</dd></div>
                    <div><dt>{{ $inst->os_version ?: '—' }}</dt><dd>نظام التشغيل</dd></div>
                    <div><dt>{{ $inst->app_version ?: '—' }} ({{ $inst->app_build ?: '—' }})</dt><dd>إصدارُ التطبيق</dd></div>
                    <div><dt>{{ $inst->locale ?: '—' }}</dt><dd>اللغة، والمنطقة {{ $inst->tz ?: '—' }}</dd></div>
                    <div><dt>{{ $inst->push_capable ? 'مُتاح' : 'غير مُتاح' }}</dt><dd>الدفع</dd></div>
                    <div><dt>{{ $dt($inst->last_seen_at) }}</dt><dd>آخر ظهور</dd></div>
                </dl>
                <p class="sub">مُعرّفُ التنصيب: <span class="mono">{{ Str::limit($inst->installation_uuid, 13, '…') }}</span>
                    @if ($inst->revoked_at)· <span class="bdg bad">مُبطَّل</span> {{ $inst->revoked_reason }}@endif</p>
            </div>
        </section>

        <section class="tc-plain"><h3>جلساتُ هذا الجهاز</h3>
            @include('mobile-platform.tabs._sessions_table', ['rows' => $device['sessions'], 'paged' => false])</section>

        <section class="tc-plain"><h3>رموزُ الدفع</h3>
            <ul class="tc-checks">
                @forelse ($device['tokens'] as $t)
                    <li class="{{ $t->revoked_at ? 't-bad' : 't-ok' }}"><b>{{ $t->platform }}، {{ $t->provider ?: '—' }}</b><span class="tc-lamp">{{ $t->revoked_at ? 'مُبطَّل' : 'حيّ' }}</span><small>آخر تأكيد {{ $dt($t->last_confirmed_at) }}</small></li>
                @empty
                    <li class="nil">لا رموزَ دفعٍ لهذا الجهاز</li>
                @endforelse
            </ul></section>

        <section class="tc-plain"><h3>آخرُ تسليمات الدفع</h3>
            @include('mobile-platform.tabs._deliveries_table', ['rows' => $device['deliveries']])</section>
    @endif

@elseif (($view ?? '') === 'session')
    {{-- ═════ تفتيشُ جلسة ═════ --}}
    <div class="toolbar"><a class="btn ghost xs" href="{{ $base(['view' => 'sessions']) }}">→ عودة للجلسات</a></div>
    @if (empty($session))
        @include('partials.empty', ['text' => 'لا جلسةَ بهذا المُعرّف', 'icon' => '🔎'])
    @else
        @php $st = $ssBadge($session); @endphp
        <section class="tc-pass">
            <h3>جلسةُ جوال <span class="bdg {{ $st['tone'] }}">{{ $st['label'] }}</span></h3>
            <p><b>{{ $session->user?->name ?? '—' }}</b> <span>{{ FieldMask::text('users', 'email', $session->user?->email) }}</span></p>
            <p>{{ $session->platform ?: '—' }} · إصدار {{ $session->app_version ?: '—' }} · آخر عنوان <span class="mono">{{ $session->last_ip ?: '—' }}</span></p>
            {{-- عمرُ الجلسة: وُلدت، استُعملت، ثم متى يموت كلُّ رمز --}}
            <ol class="tc-way">
                <li><b>أُنشئت</b><span class="mono">{{ $dt($session->created_at) }}</span></li>
                <li><b>آخر استعمال</b><span class="mono">{{ $dt($session->last_used_at) }}</span></li>
                <li><b>انتهاءُ رمز الوصول</b><span class="mono">{{ $dt($session->access_expires_at) }}</span></li>
                <li><b>انتهاءُ رمز التحديث</b><span class="mono">{{ $dt($session->refresh_expires_at) }}</span></li>
                @if ($session->revoked_at)<li><b>أُبطلت</b><span class="mono">{{ $dt($session->revoked_at) }}</span> <span>{{ $session->revoked_reason }}</span></li>@endif
            </ol>
            @unless ($session->revoked_at)
                <form method="POST" action="{{ route('mobileplatform.session.revoke', $session->id) }}"
                      data-confirm-native="إبطالُ هذه الجلسة؟ يخرج جهازُها عند أول طلب.">@csrf
                    <button type="submit" class="btn p sm">🔌 إبطالُ الجلسة</button>
                </form>
            @endunless
        </section>
    @endif

@else
    {{-- ═════ القائمة (جلسات | تنصيبات) ═════ --}}
    <nav class="tc-rooms" aria-label="العرض">
        <a href="{{ $base(['view' => 'sessions']) }}" @if ($view === 'sessions') aria-current="true" @endif>الجلسات</a>
        <a href="{{ $base(['view' => 'installs']) }}" @if ($view === 'installs') aria-current="true" @endif>التنصيبات</a>
    </nav>

    <form method="GET" class="tc-pick">
        <input type="hidden" name="tab" value="devices"><input type="hidden" name="view" value="{{ $view }}">
        <input class="inp" type="search" name="q" value="{{ $filters['q'] }}" placeholder="🔎 مستخدم…" aria-label="بحثٌ عن مستخدم">
        <select class="inp" name="platform" aria-label="المنصّة">
            <option value="">كلُّ المنصّات</option>
            <option value="ios" @selected($filters['platform'] === 'ios')>iOS</option>
            <option value="android" @selected($filters['platform'] === 'android')>Android</option>
        </select>
        @if ($view === 'sessions')
            <select class="inp" name="status" aria-label="الحالة">
                <option value="">كلُّ الحالات</option>
                <option value="active" @selected($filters['status'] === 'active')>نشطة</option>
                <option value="revoked" @selected($filters['status'] === 'revoked')>مُبطَلة</option>
            </select>
        @endif
        <button class="btn ghost sm" type="submit">ترشيح</button>
    </form>

    @if ($view === 'installs')
        <ul class="tc-shelf">
            @forelse ($rows as $i)
                <li><a href="{{ $base(['install' => $i->id]) }}" class="tc-phone" aria-label="جهاز 360: {{ $i->user?->name ?? '—' }}">
                        <p><small>{{ strtoupper($i->platform) }}</small><b>{{ $i->device_model ?: '—' }}</b><small>{{ $i->os_version ?: '—' }}</small></p></a>
                    <b>{{ $i->user?->name ?? '—' }}</b><small>إصدار {{ $i->app_version ?: '—' }}، آخر ظهور {{ $dt($i->last_seen_at) }}</small>
                    @if ($i->revoked_at)<span class="bdg bad">مُبطَّل</span>@endif <small>جهاز 360 ←</small></li>
            @empty
                <li class="nil">لا تنصيباتِ جوالٍ مسجّلةٌ بعد</li>
            @endforelse
        </ul>
        {{ $rows->links('partials.pagination_simple') }}
    @else
        @include('mobile-platform.tabs._sessions_table', ['rows' => $rows, 'paged' => true])
    @endif
@endif
