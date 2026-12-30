{{-- السكة: مجالاتُ العمل ومجموعاتُ الأدوات أيقوناتٍ في عمودٍ واحد، وضغطةٌ تفتح ما تحتها في اللوحة (lds.js).
     وبلا سكربت كلُّ زرٍّ رابطٌ يوصل إلى مساحته — والقائمةُ الكاملةُ بحُرّاسها كما كانت في اللوحة نفسِها. --}}
@php
    $ia = \App\Support\Platform\InformationArchitecture::make();
    $iaUser = auth()->user();
    $spaces = \App\Support\Platform\Workspaces::for($iaUser);   // المساحاتُ ذاتُ صفحةٍ (ترى ≥١ وحدة)
    // شارة انتباه المساحة: مجموع ما يستحق/تأخّر في وحداتها — أهمُّ إشارةٍ
    // ملاحيّة بعد العدّ نفسه، منطَّقةٌ بصلاحية المستخدم فلا تسرّب رقماً
    $wsAtt = \App\Support\Platform\Workspaces::attentionByWorkspace($iaUser);
    // ترتيبُ المجالاتِ من IA (سطحُ العمل فقط — لا الإدارة)، ثمّ ما له صفحةُ مساحة
    $iaWorkDomains = array_keys(array_filter($ia->visibleDomains($iaUser),
        fn ($d) => ($d['plane'] ?? '') === 'work'));
    $sidebarDomains = array_values(array_filter($iaWorkDomains, fn ($dk) => isset($spaces[$dk])));
@endphp
@php
    // «بوابتي» تحمل عدّاد المتأخر والمستحق اليوم — صندوقٌ لا يُعلن نفسه لا يُفتح
    $navBadges = ['alerts' => hub_expiry_count(), 'dm' => \App\Http\Controllers\Web\DmController::unreadCount(),
                  'me' => \App\Support\Collaboration\Inbox::count()];
    $navGroups = hub_top_groups(auth()->user());
    $navActive = fn ($g) => collect($g['items'])->contains(fn ($it) => request()->routeIs($it['route'])
        || request()->routeIs(\Illuminate\Support\Str::before($it['route'], '.') . '.*'));
    $railN = fn (int $n) => $n > 99 ? '99+' : $n;
    // الوحدةُ المفتوحة تُضيء مجالَها على السكة
    $railDom = request()->is('m/*') ? ($ia->primaryLocation((string) request()->route('module'))['domain'] ?? null) : (request()->is('w/*') ? (string) request()->segment(2) : null);
@endphp
<aside class="sidebar">
    <nav class="uxrail" aria-label="مجالات النظام">
        <a class="rmark" href="{{ route('dashboard') }}" aria-label="{{ setting('app.name', 'Lynomia Hub') }} — لوحة التحكم">
            @if ($logo = setting('app.logo'))
                <img src="{{ asset('storage/' . $logo) }}" alt="">
            @else
                @include('lds.mark')
            @endif
        </a>
        <a class="rbtn {{ request()->routeIs('dashboard') ? 'on' : '' }}" href="{{ route('dashboard') }}" data-tip="لوحة التحكم" aria-label="لوحة التحكم">🏠</a>
        @if (hub_can(auth()->user(), 'approvals', 'v'))
            <a class="rbtn {{ request()->is('m/approvals*') ? 'on' : '' }}" href="{{ route('m.index', 'approvals') }}" data-tip="الموافقات" aria-label="الموافقات">✋</a>
        @endif
        @foreach ($navGroups as $g)
            @php $gN = collect($g['items'])->sum(fn ($it) => (int) ($navBadges[$it['key']] ?? 0)); @endphp
            <a class="rbtn {{ $navActive($g) && ! request()->routeIs('dashboard') ? 'on' : '' }}" href="{{ route($g['items'][0]['route']) }}" data-rail="t:{{ $g['label'] }}"
               data-tip="{{ $g['label'] }}" aria-label="{{ $g['label'] }}{{ $gN ? '، ' . $gN . ' بانتظارك' : '' }}">{{ $g['icon'] }}@if ($gN)<em aria-hidden="true">{{ $railN($gN) }}</em>@endif</a>
        @endforeach
        @if ($sidebarDomains)<span class="rsep" aria-hidden="true"></span>@endif
        @foreach ($sidebarDomains as $dk)
            @php $w = $spaces[$dk]; $wa = (int) ($wsAtt[$dk] ?? 0); @endphp
            <a class="rbtn {{ $railDom === $dk && ! request()->is('m/approvals*') ? 'on' : '' }}" href="{{ route('workspace', $dk) }}" data-rail="d:{{ $dk }}"
               data-tip="{{ $w['label'] }}{{ $wa ? '، ' . $wa . ' يستحق أو تأخر' : '' }}" aria-label="{{ $w['label'] }}{{ $wa ? '، ' . $wa . ' يستحق أو تأخر' : '' }}">{{ $w['icon'] }}@if ($wa)<em class="dot" aria-hidden="true"></em>@endif</a>
        @endforeach
        <span class="rgap"></span>
        <a class="rbtn {{ request()->routeIs('system-map') ? 'on' : '' }}" href="{{ route('system-map') }}" data-tip="خريطة النظام" aria-label="خريطة النظام">🗺️</a>
        @if (hub_admin_bar_visible(auth()->user()))
            <button class="rbtn" type="button" popovertarget="adminpanel" data-tip="الإدارة والإعدادات" aria-label="الإدارة والإعدادات">⚙️</button>
        @endif
        <button class="rbtn" type="button" data-rail="*" data-tip="القائمة كاملة (Ctrl+B)" aria-label="القائمة كاملة">☰</button>
    </nav>
    <div class="navpanel" id="navpanel">
    <div class="brand"><a href="{{ route('dashboard') }}">
        @if ($logo = setting('app.logo'))
            <img src="{{ asset('storage/' . $logo) }}" alt="" style="height:26px;border-radius:6px">
        @else
            <span class="dot"></span>
        @endif
        {{ setting('app.name', 'Lynomia Hub') }}</a>
        <button class="navpin" type="button" data-focus-toggle title="ثبّت القائمة بجانب الصفحة (Ctrl+B)" aria-label="ثبّت القائمة بجانب الصفحة">📌</button></div>
    <div class="navfilter"><input type="search" data-nav-filter autocomplete="off" aria-label="تصفية القائمة" placeholder="تصفية القائمة…"></div>
    <nav>
        <p class="navnone" hidden>لا بند بهذا الاسم — جرّب البحث الشامل أعلى الصفحة.</p>
        <a class="ni top {{ request()->routeIs('dashboard') ? 'on' : '' }}" @if (request()->routeIs('dashboard')) aria-current="page" @endif href="{{ route('dashboard') }}">🏠 لوحة التحكم</a>

        {{-- مثبّتاتي — رصيفٌ شخصيّ فوق كل شيء: نقرةٌ واحدة لوجهتك اليومية.
             لا يظهر لمن لم يثبّت شيئاً بعد، فلا يزحم شريطَ المبتدئ. --}}
        @php $pins = hub_pins(auth()->user()); @endphp
        @if ($pins)
            <div class="navsection">📌 مثبّتاتي</div>
            @foreach ($pins as $p)
                @php $pOn = request()->routeIs($p['route']) && ($p['args'] ? request()->is('m/' . $p['args'][0] . '*') : true); @endphp
                <div class="pinrow">
                    <a class="ni {{ $pOn ? 'on' : '' }}" @if ($pOn) aria-current="page" @endif
                       href="{{ route($p['route'], $p['args']) }}">{{ $p['label'] }}</a>
                    <form method="POST" action="{{ route('prefs.pin') }}" class="pinx">@csrf
                        <input type="hidden" name="token" value="{{ $p['token'] }}">
                        <button type="submit" title="إزالة من المثبّتات" aria-label="إزالة من المثبّتات">✕</button>
                    </form>
                </div>
            @endforeach
        @endif

        {{-- مساحات العمل — المجالاتُ من IA (مصدرُ الحقيقةِ الواحد · P4): بترتيب IA،
             كلُّ مجالٍ قابلٌ للطيّ يكشف «نظرة عامة» (صفحةَ /w) وأقسامَه المرئيّة. لا حذف:
             كلُّ مساحةٍ كانت رابطاً صار «نظرة عامة» بنقرةٍ داخل مجالها، وبيانُ الوحدات
             حيٌّ عبر صفحة المساحة و⌘K. مرشّحةٌ بالصلاحية (لا يظهر مجالٌ بلا محتوى مرئيّ).
             التسمية/الأيقونة من المساحة نفسها (اتّساقٌ مع ترويسة الصفحة)؛ الإدارةُ (نظام)
             تبقى في ترس البار العلوي لا هنا. --}}
        @if ($sidebarDomains)
            <div class="navsection">مساحات العمل</div>
            @foreach ($sidebarDomains as $dk)
                @php
                    $w   = $spaces[$dk];
                    $dOn = request()->is('w/' . $dk) || request()->is('w/' . $dk . '/*');
                    $wa  = (int) ($wsAtt[$dk] ?? 0);
                    $secs = $ia->visibleSections($iaUser, $dk);
                @endphp
                <details data-nav="d:{{ $dk }}" @class(['act' => $dOn]) {{ $dOn ? 'open' : '' }}>
                    <summary>{{ $w['icon'] }} {{ $w['label'] }}@if ($wa)<span class="nbdg wsatt" title="{{ $wa }} يستحق أو تأخّر">{{ $wa }}</span>@endif</summary>
                    <a class="ni {{ request()->is('w/' . $dk) ? 'on' : '' }}" @if (request()->is('w/' . $dk)) aria-current="page" @endif href="{{ route('workspace', $dk) }}">🗂 نظرة عامة</a>
                    @foreach ($secs as $sk => $s)
                        <a class="ni" href="{{ route('workspace', $dk) }}#sec-{{ $sk }}">{{ $s['label'] }}</a>
                    @endforeach
                </details>
            @endforeach
        @endif

        {{-- منطقة الأدوات واللوحات — روابط مجموعةً في أقسام بدل قائمة مسطّحة --}}
        @php
            // **وكلُّ شارةٍ تقول ماذا تعدّ** (W-3 · الطور ١٦٧). شارةُ الرادارِ تعدّ
            // المتأخّرَ وما ينتهي خلال ٧ أيام، والبابُ الذي تفتحه يسرد النافذةَ
            // كلَّها — فرقمان مختلفان تحت كلمتَين متطابقتَين ما لم تُقَل النافذة.
            $navBadgeTitles = ['alerts' => 'متأخّرٌ أو ينتهي خلال ٧ أيام — والرادارُ خلف الرابط '
                                           . hub_radar_window() . ' يوماً'];
        @endphp
        <div class="navsection">الأدوات واللوحات</div>
        @foreach ($navGroups as $g)
            @php
                $gActive = $navActive($g);
                $gCount  = collect($g['items'])->sum(fn ($it) => (int) ($navBadges[$it['key']] ?? 0));
            @endphp
            {{-- data-nav: مفتاح تذكُّر الفتح/الإغلاق في المتصفح · act: المجموعة النشطة لا يغلقها المحفوظ --}}
            <details data-nav="t:{{ $g['label'] }}" @class(['act' => $gActive]) {{ $g['open'] || $gActive ? 'open' : '' }}>
                <summary>{{ $g['icon'] }} {{ $g['label'] }}@if ($gCount)<span class="nbdg">{{ $gCount }}</span>@endif</summary>
                @foreach ($g['items'] as $it)
                    @php $niOn = request()->routeIs($it['route']) || request()->routeIs(\Illuminate\Support\Str::before($it['route'], '.') . '.*'); @endphp
                    <a class="ni {{ $niOn ? 'on' : '' }}" @if ($niOn) aria-current="page" @endif href="{{ route($it['route']) }}">{{ $it['label'] }}@if (($b = (int) ($navBadges[$it['key']] ?? 0)))<span class="nbdg" @if (($bt = $navBadgeTitles[$it['key']] ?? null)) title="{{ $bt }}" @endif>{{ $b }}</span>@endif</a>
                @endforeach
            </details>
        @endforeach

        {{-- منطقة الوحدات — بيانات النظام الـ٧١.
             نمط التنقل الافتراضي «spaces» يعتمد مساحات العمل ويطوي هذه القائمة
             المفصّلة (لا حذف: كل مسار /m/* حيّ، وأي وحدة تُبلَّغ من صفحة مساحتها
             أو ⌘K). من يختار «classic» في التخصيص يرى القائمة الكاملة كما كانت.
             الوحدة النشطة تُبقي القائمة ظاهرةً حتى في نمط المساحات كي لا يفقد
             المستخدم سياقه أثناء تصفّح وحدة. --}}
        @php $navStyle = hub_pref('nav.style', 'spaces'); @endphp
        @if ($navStyle === 'classic' || request()->is('m/*'))
            <div class="navsection">الوحدات</div>
            @foreach (hub_nav(auth()->user()) as $g)
                @php $active = collect($g['items'])->contains(fn ($it) => request()->is('m/' . $it['key'] . '*')); @endphp
                <details data-nav="m:{{ $g['g'] }}" @class(['act' => $active]) {{ $active ? 'open' : '' }}>
                    <summary>{{ $g['icon'] }} {{ $g['g'] }}</summary>
                    @foreach ($g['items'] as $it)
                        @php $miOn = request()->is('m/' . $it['key'] . '*'); @endphp
                        <a class="ni {{ $miOn ? 'on' : '' }}" @if ($miOn) aria-current="page" @endif href="{{ route('m.index', $it['key']) }}">{{ $it['label'] }}</a>
                    @endforeach
                </details>
            @endforeach
        @endif

        {{-- قسم «النظام» انتقل إلى قائمة الترس ⚙️ في البار العلوي — الجانبي للعمل اليومي فقط --}}
    </nav>
    <button class="navall" type="button" data-rail="*">القائمة كاملة</button>

    {{-- رقم الإصدار — مصدره ملف VERSION عبر config('hub.version')، فيتحدّث تلقائياً مع كل رفعة --}}
    {{-- على الجوال وحدَه: ما أُخلي من الترويسة كي تبقى صفّاً واحداً --}}
    <div class="sidemore">
        @if (hub_admin_bar_visible(auth()->user()))<button type="button" popovertarget="adminpanel">⚙️ الإدارة</button>@endif
        <a href="{{ route('system-map') }}">🗺️ خريطة النظام</a>
        <button type="button" data-theme-toggle>🌓 الوضع الليلي</button>
        <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">🚪 خروج</button></form>
    </div>
    <div class="sidefoot">
        <span class="verbadge" title="إصدار النظام">v{{ config('hub.version') }}</span>
    </div>
    </div>
</aside>
