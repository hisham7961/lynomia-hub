@use('App\Support\Platform\Modules\FieldMask')
{{-- مركزُ المحطة 360 (الكيان 360 · §19–27) — قشرةُ تبويباتٍ فوق المصادر القائمة:
     النظرة · الأشخاص+تاريخ · الأصول+تاريخ · النقاط · الجرد · المشروع · النشاط.
     **تجميعٌ لا محرّكٌ ثانٍ:** الشاغلُ `current_employee_id`، والأصولُ `assets.station_id`،
     وتاريخُها `asset_custody.station_id`، والنقاطُ `endpoint_devices.station_id`، والجردُ عبر
     أصولها، والمشروعُ المباشرُ `stations.project_id` والمشتقُّ (موسوم). الكتابةُ (إسناد/إخلاء)
     تبقى في `StationController` المقفل. المحطاتُ داخليّةٌ (لا عميل — البوّابةُ تردّه ٤٠٤). --}}
@php
    $u = auth()->user();
    $st360 = new \App\Support\Assets\Station360;
    $stCan = hub_can($u, 'stations', 'e');
    $stNoWho = FieldMask::hidden('stations', 'currentEmployeeId');   // محجوبٌ لا «متاحة»
    $stHolder = $row->current_employee_id
        ? (hub_ref_labels('users', [$row->current_employee_id])[$row->current_employee_id] ?? 'حسابٌ محذوف')
        : null;
    $stQr = $row->code ? \App\Support\Documents\Qr::svg(route('stations.code', $row->code), 96) : '';

    $stOv = $st360->overview($row, $u);
    $stAssets = $st360->currentAssets($row, $u);
    $stAssetHist = $st360->assetHistory($row, $u);
    $stProj = $st360->projectContext($row, $u);

    $stHist = $stNoWho ? collect() : \App\Models\StationAssignment::where('station_id', $row->id)
        ->orderByDesc('at')->orderByDesc('id')->limit(20)->get();
    $stNames = \Illuminate\Support\Facades\DB::table('users')
        ->whereIn('id', $stHist->pluck('user_id')->merge($stHist->pluck('by_id'))->filter()->unique())
        ->pluck('name', 'id');
    $stHolderNames = hub_ref_labels('users', $stAssets->pluck('holder_id')->filter()->unique()->all());

    $stTabs = array_values(array_filter([
        ['overview', '🪑 النظرة'],
        ['people', '👥 الأشخاص'],
        hub_can($u, 'assets', 'v') ? ['assets', '💻 الأصول'] : null,
        (hub_can($u, 'endpoints', 'v')) ? ['endpoints', '🛡️ النقاط'] : null,
        hub_can($u, 'assets', 'v') ? ['inventory', '📦 الجرد'] : null,
        hub_can($u, 'projects', 'v') ? ['project', '🗂️ المشروع'] : null,
        ['activity', '📅 النشاط'],
    ]));
    $stFirst = $stTabs[0][0];
@endphp

<div class="tc-seat" data-cc-st>
    <nav class="tabs" aria-label="أقسام المحطة">
        @foreach ($stTabs as [$stK, $stLbl])
            <a class="tab {{ $stK === $stFirst ? 'on' : '' }}" href="#ccs-{{ $stK }}"
               data-cstab="{{ $stK }}" @if ($stK === $stFirst) aria-current="page" @endif>{{ $stLbl }}</a>
        @endforeach
    </nav>

    {{-- ═══════════ ① النظرة ═══════════ --}}
    <section id="ccs-overview" data-cspanel="overview" class="ccpanel {{ $stFirst === 'overview' ? 'on' : '' }}">
        {{-- المقعدُ كما هو في المكان: لافتتُه بكودها، والجالسُ عليه، وما حوله --}}
        <div class="plate {{ $stOv['occupant'] || $stNoWho ? 'taken' : 'free' }}">
            <div class="sign">{!! $stQr ?: '' !!}<div><small>كود المحطة</small><b class="mono">{{ FieldMask::text('stations', 'code', $row->code ?: '—') }}</b><small>يُمسَح بـ<code>s/{code}</code></small></div></div>
            <div class="chair"><i aria-hidden="true">{{ $stOv['occupant'] ? mb_substr($stOv['occupant'], 0, 1) : '' }}</i><div><small>الشاغلُ الحاليّ</small><b>{{ $stNoWho ? FieldMask::TEXT : ($stOv['occupant'] ?: 'متاحة') }}</b></div></div>
            <p class="where">
                @foreach ([$row->facility, $row->zone, $row->desk, $row->dept] as $pl)@if ($pl)<span>{{ \Illuminate\Support\Str::limit($pl, 30) }}</span>@endif @endforeach
            </p>
        </div>
        <ul class="tc-facts">
            @if ($stOv['assets'] !== null)<li><b>{{ $stOv['assets'] }}</b>أصولٌ بالمحطة</li>@endif
            @if ($stOv['endpoints'] !== null)<li><b>{{ $stOv['endpoints'] }}</b>نقاطٌ طرفية</li>@endif
            @if ($stOv['project'])<li><b>{{ \Illuminate\Support\Str::limit($stOv['project'], 18) }}</b>المشروع (مباشر)</li>@endif
            @if ($stOv['inventory'])<li><b>{{ substr((string) $stOv['inventory']['last_at'], 0, 10) }}</b>آخرُ جرد، {{ $stOv['inventory']['scanned'] }}/{{ $stOv['inventory']['total'] }} أصل</li>@endif
        </ul>

        <div class="card" style="--mh:{{ hub_mod_look($module)['color'] }}">
            <h3 class="cardtitle">📋 البيانات</h3>
            @include('partials.record_fields')
        </div>
    </section>

    {{-- ═══════════ ② الأشخاص (الشاغلُ الحاليُّ + تاريخُ الإسناد §20/§21) ═══════════ --}}
    <section id="ccs-people" data-cspanel="people" class="ccpanel {{ $stFirst === 'people' ? 'on' : '' }}">
        <div class="card">
            <h3 class="cardtitle">👤 الإشغال
                @if ($stNoWho)<span class="bdg">الشاغل {{ FieldMask::TEXT }}</span>@elseif ($stHolder)<span class="bdg ok">لـ{{ $stHolder }}</span>@else<span class="bdg g">متاحة — بلا شاغل</span>@endif
                @if ($row->current_employee_id && hub_can($u, 'hr', 'v'))
                    @php $stOccEmp = \App\Models\Employee::where('user_id', $row->current_employee_id)->whereNull('deleted_at')->orderBy('id')->first(); @endphp
                    @if ($stOccEmp)<a class="btn ghost xs" href="{{ route('portal.employee', $stOccEmp->id) }}">🗂️ ملفُّ الموظف 360 ←</a>@endif
                @endif
            </h3>
            <div class="sub" style="margin-bottom:8px">مقعدٌ دائمٌ يشغله موظفٌ واحدٌ في المرة — والإسنادُ/الإخلاءُ يُسجَّلان في التاريخ.</div>
            @if ($stCan)
                <div class="two-forms">
                    <form method="POST" action="{{ route('stations.assign', $row->id) }}">
                        @csrf
                        <div class="sub" style="margin-bottom:7px">👤 <b>إسنادُ المحطة لموظف</b> — يُسجَّل ويُدقَّق.</div>
                        <div class="fg"><div class="fld"><label for="st-user">المُسنَد إليه</label>
                            <select class="inp" id="st-user" name="user_id" required><option value=""></option>
                                @foreach (hub_ref_options('users', $row->current_employee_id) as $uid => $uname)
                                    <option value="{{ $uid }}" @selected((string) $row->current_employee_id === (string) $uid)>{{ $uname }}</option>
                                @endforeach
                            </select></div>
                            <div class="fld fw"><label for="st-note">ملاحظة (اختياري)</label>
                                <input class="inp" id="st-note" name="note" maxlength="500" placeholder="مثال: مقعدٌ دائمٌ في قسم الدعم"></div></div>
                        {{-- عهدةُ الشاغلِ تتبعه إلى مقعدِه — **بخيارٍ لا إجبار** (§30):
                             أصلٌ قد يكون بيدِ موظّفٍ وعلى محطةٍ معاً، وهاتفٌ محمولٌ
                             لا يُثبَّت على مكتب. والنقلُ يُقيَّد في دفترِ العهدة. --}}
                        @if (hub_can(auth()->user(), 'assets', 'e'))
                            <label class="sub" style="display:flex;gap:7px;align-items:flex-start;margin-top:9px;cursor:pointer">
                                <input type="checkbox" name="move_custody" value="1" checked style="margin-top:3px">
                                <span>📦 <b>انقل عهدةَ الموظّفِ إلى هذه المحطة</b> — كلُّ أصلٍ بيدِه
                                    يُسنَد لهذا المقعد، ويُقيَّد النقلُ في دفترِ العهدة أثراً مدقَّقاً.</span>
                            </label>
                        @endif
                        <button class="btn p sm" style="margin-top:10px">👤 تسجيل الإسناد</button>
                    </form>
                    @if ($row->current_employee_id)
                        <form method="POST" action="{{ route('stations.vacate', $row->id) }}"
                              data-confirm="إخلاءُ المحطة من {{ $stHolder }}؟ تعود «متاحة» ويبقى الإخلاءُ أثراً.">
                            @csrf
                            <div class="sub" style="margin-bottom:7px">📤 <b>إخلاءُ المحطة</b> — عند مغادرة الموظف أو تغيير مقعده.</div>
                            <div class="fg"><div class="fld fw"><label for="st-vnote">ملاحظة (اختياري)</label>
                                <input class="inp" id="st-vnote" name="note" maxlength="500" placeholder="مثال: انتقل لمقعدٍ آخر"></div></div>
                            <button class="btn sm" style="margin-top:10px">📤 تسجيل الإخلاء</button>
                        </form>
                    @endif
                </div>
            @else
                <div class="sub">تسجيلُ الإسناد والإخلاء يتطلّب صلاحية تعديل المحطات.</div>
            @endif
        </div>

        @if ($stHist->count())
            <div class="card">
                <h3 class="cardtitle">🕐 تاريخ الأشخاص <span class="sub">من جلس عليها ومتى أُخلي — ما لا يقوله «الشاغل الحالي»</span></h3>
                <ol class="log">
                    @foreach ($stHist as $h)
                        <li class="{{ $h->action === 'vacate' ? 't-g' : 't-ok' }}"><time class="mono">{{ $h->at ? $h->at->format('Y-m-d H:i') : '—' }}</time>
                            <div><b>{{ $h->user_id ? ($stNames[$h->user_id] ?? 'حسابٌ محذوف') : 'بلا شخص' }}</b> {{ $h->action === 'vacate' ? 'إخلاء' : 'إسناد' }}
                                <small>{{ \Illuminate\Support\Str::limit($h->note ?? '', 60) ?: 'بلا ملاحظة' }} · بيد {{ $h->by_id ? ($stNames[$h->by_id] ?? '—') : '—' }}</small></div></li>
                    @endforeach
                </ol>
            </div>
        @endif
    </section>

    {{-- ═══════════ ③ الأصول (الحاليّةُ + تاريخُ الوضع §22/§23) ═══════════ --}}
    @if (hub_can($u, 'assets', 'v'))
        <section id="ccs-assets" data-cspanel="assets" class="ccpanel {{ $stFirst === 'assets' ? 'on' : '' }}">
            <div class="card">
                <h3 class="cardtitle">💻 أصولُ المحطة الحاليّة @unless ($stOv['assets_masked'])<span class="bdg g">{{ $stAssets->count() }}</span>@endunless</h3>
                @if ($stOv['assets_masked'])
                    <div class="sub">محطةُ الأصل {{ FieldMask::TEXT }}، فلا تُسرَد أصولُ هذا المقعد.</div>
                @elseif ($stAssets->isEmpty())
                    @include('partials.empty', ['text' => 'لا أصلَ مُسنَدٌ لهذه المحطة الآن', 'icon' => '💻'])
                @else
                    <ul class="desk">
                        @foreach ($stAssets as $a)
                            <li><a href="{{ route('m.show', ['assets', $a->id]) }}">{{ FieldMask::title('assets', $a) }}</a>
                                @if ($a->code)<span class="mono">{{ $a->code }}</span>@endif
                                <small>{{ FieldMask::text('assets', 'type', $a->type ?: '—') }} · {{ FieldMask::hidden('assets', 'holderId') ? 'الحائز ' . FieldMask::TEXT : ($a->holder_id ? ($stHolderNames[$a->holder_id] ?? '—') : 'بلا حائز') }}</small>
                                @if ($a->status)<span class="bdg {{ hub_tone($a->status) }}">{{ $a->status }}</span>@endif</li>
                        @endforeach
                    </ul>
                    <div class="sub" style="margin-top:6px">«الحائزُ» عهدةُ الأصلِ (مَن بيده) — مستقلٌّ عن «المحطة» (مقعدِه الفيزيائيّ).</div>
                @endif
            </div>

            @if ($stAssetHist->isNotEmpty())
                <div class="card">
                    <h3 class="cardtitle">🕐 تاريخُ أصولِ المحطة <span class="sub">إسنادُ/إخلاءُ الأصولِ من المقعد — من `asset_custody`</span></h3>
                    <ol class="log">
                        @foreach ($stAssetHist as $h)
                            <li class="t-g"><time class="mono">{{ $h->at ? substr((string) $h->at, 0, 16) : '—' }}</time>
                                <div><a href="{{ route('m.show', ['assets', $h->asset_id]) }}">{{ $h->asset_name }}</a> {{ $h->action }} <small>بيد {{ $h->actor_name ?? '—' }}</small></div></li>
                        @endforeach
                    </ol>
                </div>
            @endif
        </section>
    @endif

    {{-- ═══════════ ④ النقاط الطرفية (§24) ═══════════ --}}
    @if (hub_can($u, 'endpoints', 'v'))
        <section id="ccs-endpoints" data-cspanel="endpoints" class="ccpanel {{ $stFirst === 'endpoints' ? 'on' : '' }}">
            @include('partials.endpoint_devices')
            <div class="sub" style="margin-top:6px">عضويّةُ المحطة لا تمنح إدارةَ النقاط — الأوامرُ والتسجيلُ بمساراتها المقفلة.</div>
        </section>
    @endif

    {{-- ═══════════ ⑤ الجرد (عبر أصولِ المحطة §25) ═══════════ --}}
    @if (hub_can($u, 'assets', 'v'))
        <section id="ccs-inventory" data-cspanel="inventory" class="ccpanel {{ $stFirst === 'inventory' ? 'on' : '' }}">
            <div class="card">
                <h3 class="cardtitle">📦 حالةُ الجرد</h3>
                @if ($stOv['inventory'])
                    <div style="display:flex;gap:18px;flex-wrap:wrap">
                        <div><div class="sub">آخرُ مسح</div><b class="mono">{{ substr((string) $stOv['inventory']['last_at'], 0, 16) }}</b></div>
                        <div><div class="sub">النتيجة</div><b>{{ $stOv['inventory']['result'] ?: '—' }}</b></div>
                        <div><div class="sub">أصولٌ مُسِحت</div><b class="mono">{{ $stOv['inventory']['scanned'] }} / {{ $stOv['inventory']['total'] }}</b></div>
                    </div>
                    <div class="sub" style="margin-top:8px">لا رابطَ جردٍ مباشرٌ للمحطة — يُشتقُّ عبرَ أصولِها (`assets.station_id`).
                        <a href="{{ route('inventory.center') }}">مركزُ الجرد ←</a></div>
                @else
                    <div class="sub">{{ $stOv['assets_masked'] ? 'محطةُ الأصل ' . FieldMask::TEXT . '، فلا يُحسَب جردُ هذا المقعد.' : 'لا فحصَ جردٍ مسجَّلٌ لأصولِ هذه المحطة بعد.' }}</div>
                @endif
            </div>
        </section>
    @endif

    {{-- ═══════════ ⑥ المشروع (مباشرٌ + مشتقٌّ موسوم §27) ═══════════ --}}
    @if (hub_can($u, 'projects', 'v'))
        <section id="ccs-project" data-cspanel="project" class="ccpanel {{ $stFirst === 'project' ? 'on' : '' }}">
            <div class="card">
                <h3 class="cardtitle">🗂️ سياقُ المشروع</h3>
                @if ($stProj['direct'])
                    <div class="crow"><span class="bdg ok">مباشر</span>
                        <a class="chip" href="{{ route('m.show', ['projects', $stProj['direct']['id']]) }}">🗂️ {{ $stProj['direct']['name'] }}</a></div>
                    <div class="sub" style="margin:4px 0 10px">إسنادٌ مباشرٌ للمحطة (`stations.project_id`).</div>
                @else
                    <div class="sub" style="margin-bottom:10px">{{ FieldMask::hidden('stations', 'projectId') ? 'مشروعُ المحطة ' . FieldMask::TEXT . '.' : 'لا مشروعَ مُسنَدٌ مباشرةً لهذه المحطة.' }}</div>
                @endif
                @if ($stProj['derived']->isNotEmpty())
                    <div class="sub" style="margin-bottom:6px"><span class="bdg wn">مشتقٌّ لا مباشر</span> — مشاريعُ أصولٍ عند المحطة مخصَّصةٌ لها (سياقٌ غيرُ مباشرٍ، لا إسناد):</div>
                    <div class="crow" style="flex-wrap:wrap">
                        @foreach ($stProj['derived'] as $dp)
                            <a class="chip" href="{{ route('m.show', ['projects', $dp->id]) }}" title="عبرَ أصلٍ بالمحطة">🔗 {{ $dp->name }}</a>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>
    @endif

    {{-- ═══════════ ⑦ النشاط (الأبناءُ العامّون + الملفُّ + الخطُّ الزمنيّ + النقاش) ═══════════ --}}
    <section id="ccs-activity" data-cspanel="activity" class="ccpanel {{ $stFirst === 'activity' ? 'on' : '' }}">
        @include('partials.dossier')
        @include('partials.record_list', ['children' => $children, 'ownerId' => $row->id])
        @include('partials.timeline', ['timeline' => $timeline])
        @include('partials.comments', ['cModule' => $module, 'cRecordId' => $row->id, 'comments' => $comments, 'users' => $cUsers])
    </section>
</div>

<script @cspNonce>
    (function () {
        document.querySelectorAll('[data-cc-st]').forEach(function (box) {
            var tabs = box.querySelectorAll('[data-cstab]');
            var panels = box.querySelectorAll('[data-cspanel]');
            tabs.forEach(function (t) {
                t.addEventListener('click', function (e) {
                    e.preventDefault();
                    var key = t.getAttribute('data-cstab');
                    tabs.forEach(function (x) {
                        var on = x === t;
                        x.classList.toggle('on', on);
                        if (on) { x.setAttribute('aria-current', 'page'); } else { x.removeAttribute('aria-current'); }
                    });
                    panels.forEach(function (p) { p.classList.toggle('on', p.getAttribute('data-cspanel') === key); });
                });
            });
        });
    })();
</script>
