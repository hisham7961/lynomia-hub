@extends('layouts.app')
@section('title', 'باني مؤشرات KPI')
@section('content')
@php
    $f = (array) ($editing?->formula ?? []);
    $selA = (array) ($f['a'] ?? []);
    $selB = (array) ($f['b'] ?? []);
    $combine = hub_str($f['combine'] ?? 'none', 'none');
    $num = fn ($v, $k) => \App\Support\Insights\KpiCentre::figure($v, (bool) $k['money'], $k['unit'], $k['kind'] ?? null);
@endphp

<div class="hero">
    <div>
        <h2>📈 باني مؤشرات KPI</h2>
        <div class="sub">عدٌّ أو مجموعٌ أو متوسطٌ فوق أي وحدة، أو نسبةٌ بين مقياسين — محسوبةٌ حيّاً من بياناتك.</div>
    </div>
</div>

{{-- ═══ مركزُ المؤشّرات (WP-8.5 · §6.9 · §47) ═══
     صحّةُ كل مؤشّرٍ في خانةٍ واحدة، ثم **قائمةُ «خارج الهدف»** صراحةً — وهي
     سؤالُ §47 حرفياً. و«لا يُقاس» خانةٌ قائمةُ الذات: مؤشّرٌ يُرشِّح حالةً لا
     يعرفها السجلّ يقرأ صفراً أبداً، وصفرٌ مقابلَ هدفٍ صفرٍ نزولاً كان يُعرض
     «على الهدف» — فالنظامُ يهنّئ نفسَه على قياسٍ لم يقع. --}}
@php
    $healthTone = ['on' => 'ok', 'warn' => 'wn', 'off' => 'bad', 'dead' => 'wn', 'nodata' => 'g', 'notarget' => 'g'];
    $H = \App\Support\Insights\KpiCentre::HEALTH;
    $rowsById = collect($rows)->keyBy('id');
    $canRemediate = hub_monitor() && hub_can(auth()->user(), 'tasks', 'a');
@endphp

@if (count($rows))
    <ul class="pe-sig" aria-label="صحّة المؤشّرات">
        <li class="all"><b>{{ $summary['total'] }}</b><span>مؤشّرات نشطة</span></li>
        <li class="on"><b>{{ $summary['on'] }}</b><span>{{ $H['on'] }}</span></li>
        <li class="wn"><b>{{ $summary['warn'] }}</b><span>{{ $H['warn'] }}</span></li>
        <li class="off"><b>{{ $summary['off'] }}</b><span>خارج الهدف</span></li>
        <li class="dead" title="فلترٌ لا يطابق سجلّ وحدته، أو معادلةٌ لا تُحسب"><b>{{ $summary['dead'] + $summary['nodata'] }}</b><span>لا يُقاس</span></li>
        <li><b>{{ $summary['notarget'] }}</b><span>بلا هدف — لا يُحكم عليه</span></li>
    </ul>
    @unless ($org)<p class="sub">القيم هنا ضمن نطاقك. الاتجاه وتحليل الذكاء محسوبان على المنشأة كلها، فيظهران لمن يراها كلها فقط.</p>@endunless
@endif

{{-- المؤشرات: كل واحد بمعادلته وأزراره — لا بطاقةٌ صمّاء لا يُعرف مِمَّ حُسبت --}}
@if (count($kpis))
    <div class="pe-wall">
        @foreach ($kpis as $i => $k)
            @php
                $x = $rowsById[$k['id']] ?? null; $xv = $x;
                $gOk = $k['value'] !== null && $k['target'] !== null && (float) $k['target'] > 0 && (float) $k['value'] >= 0 && ! ($x['foreign'] ?? false);
                $gMax = $gOk ? max((float) $k['value'], (float) $k['target']) * 1.18 : 1;
                $pts = collect($x['trend']['series'] ?? [])->pluck('value')->map(fn ($v) => (float) $v)->values();
                $pLo = $pts->min(); $pR = max(0.0001, $pts->max() - $pLo);
            @endphp
            <article class="{{ $k['active'] ? '' : 'off' }} {{ $editing?->id === $k['id'] ? 'edt' : '' }} {{ 'k-' . ($x['health'] ?? 'nodata') }}">
                {{-- العدّاد: القوسُ الداخليُّ القيمةُ، والخارجيُّ منطقةُ الهدف --}}
                <div class="dial {{ $gOk ? '' : 'nil' }} {{ $k['good'] === 'up' ? 'up' : 'down' }}" style="--v:{{ $gOk ? round($k['value'] / $gMax * 100, 1) : 0 }};--t:{{ $gOk ? round($k['target'] / $gMax * 100, 1) : 0 }}">
                    @php $said = $xv ? $xv['shown'] : ($k['value'] === null ? '—' : $num($k['value'], $k)); @endphp
                    {{-- الرقمُ لا ينكسر على سطرين: يصغر بقدر طوله، والوحدةُ وحدَها تنزل تحته --}}
                    <b class="{{ $k['tone'] === 'bad' ? 'txt-bad' : '' }}" style="--len:{{ max(array_map('mb_strlen', explode(' ', $said))) }}">{{ $said }}</b>
                    @if ($k['target'] !== null)
                        <span class="bdg {{ $k['tone'] ?: 'g' }}">
                            الهدف {{ $xv ? $xv['target_shown'] : $num($k['target'], $k) }} {{ $k['good'] === 'up' ? '↑' : '↓' }}
                        </span>
                    @endif
                </div>
                <div class="say">
                    <h3>{{ $k['name'] }}</h3>
                    @unless ($k['active'])<span class="bdg" title="لا يظهر في اللوحات ولا الملخّص">⏸ موقوف</span>@endunless
                    @if ($k['value'] === null)
                        <span class="bdg wn" title="وحدةٌ خارج نطاقك، أو عمودٌ غير رقمي، أو قسمةٌ على صفر">لا تُحسب{{ $k['why'] !== null ? ': ' . $k['why'] : '' }}</span>
                    @endif
                    @if ($x)
                        <span class="bdg {{ $healthTone[$x['health']] ?? '' }}">{{ $x['health_label'] }}</span>
                        @if ($x['variance'] !== null)
                            <span class="bdg g mono" title="القيمة − الهدف، بإشارة الاتجاه">
                                انحراف {{ $x['variance'] > 0 ? '+' : '' }}{{ $num($x['variance'], $x) }}</span>
                        @endif
                        @if ($x['trend']['delta'] !== null)
                            <span class="bdg g mono" title="من أوّل نقطةٍ إلى آخرها في اللقطة اليومية">
                                {{ $x['trend']['dir'] === 'up' ? '↑' : ($x['trend']['dir'] === 'down' ? '↓' : '→') }}
                                {{ $num($x['trend']['delta'], $x) }} · {{ $x['trend']['points'] }} نقطة</span>
                        @endif
                    @endif
                    @if ($pts->count() > 1)
                        <svg class="spark" viewBox="0 0 200 40" preserveAspectRatio="none" role="img" aria-label="اتجاه المؤشّر: من {{ $num($pts->first(), $x) }} إلى {{ $num($pts->last(), $x) }}"><polyline points="{{ $pts->map(fn ($v, $n) => round($n / ($pts->count() - 1) * 200, 1) . ',' . round(36 - ($v - $pLo) / $pR * 32, 1))->implode(' ') }}"/></svg>
                    @endif
                    {{-- المعادلة بالعربية: تُقرأ قبل التعديل وقبل الحذف --}}
                    <div class="sub">🧮 {{ $k['explain'] }}</div>
                    @if ($x)
                        @include('kpis._from', ['rule' => $x['rule'], 'cut' => $x['org'] && $x['rule']['since'], 'restarts' => $x['trend_restarts']])
                        <div class="sub">
                            📐 {{ $x['kind_label'] }}
                            @if ($x['owner']) · 👤 {{ $x['owner'] }}@endif
                            @if ($x['period']) · 🗓️ {{ $x['period'] }}@endif
                        </div>
                        {{-- **من أين جاء الهدف؟** رقمٌ صامتٌ في لوحةِ إدارةٍ يُحاسَب به
                             أحدٌ على ما لم يلتزم به — فالنسبُ يُعرض مع الرقم لا بعده. --}}
                        @if ($x['target'] !== null && $x['target_basis'])
                            <div class="sub">
                                @if ($x['target_basis'] === 'baseline')
                                    <span class="bdg g">📏 خطُّ أساسٍ مقيس</span>
                                @elseif ($x['target_basis'] === 'policy')
                                    <span class="bdg g">📜 التزامٌ معلَن</span>
                                @else
                                    <span class="bdg g">✍️ تقديرٌ مبدئيّ</span>
                                @endif
                                {{ $x['target_note'] }}
                            </div>
                        @endif
                        @if ($x['missing'] || $x['needs_owner'])
                            <div class="sub" style="color:var(--watch)">
                                🧩 ناقصُ الإعداد:
                                {{ implode(' · ', array_merge($x['missing'], $x['needs_owner'] ? ['بلا مالك'] : [])) }}
                            </div>
                        @endif
                        {{-- **المرشَّحُ بدليله** — والاعتمادُ نقرةٌ واعية، لا إسنادٌ يقع وحدَه --}}
                        @php $sug = ($suggest ?? [])[$k['id']] ?? null; @endphp
                        @if ($x['needs_owner'] && $sug)
                            <div class="sub">
                                @if ($sug['user_id'])
                                    🎯 <b>المرشَّح:</b> {{ $sug['name'] }}
                                    <span class="bdg {{ $sug['confidence'] === 'strong' ? 'ok' : 'wn' }}">
                                        {{ $sug['confidence'] === 'strong' ? 'دليلٌ قويّ' : 'دليلٌ ضعيف — راجِعه' }}</span>
                                    <form method="POST" action="{{ route('kpis.adopt', $k['id']) }}" style="display:inline">
                                        @csrf<button class="btn ghost xs">✓ اعتمد</button>
                                    </form>
                                    <div class="sub">{{ $sug['why'] }}</div>
                                @else
                                    🎯 <b>لا مرشَّح:</b> {{ $sug['why'] }}
                                @endif
                            </div>
                        @endif
                    @endif
                    @if ($x)
                        @foreach ($x['dead'] as $d)
                            <div class="sub" style="color:var(--watch)">
                                ⚠️ فلترٌ لا يطابق السجل: «{{ $d['status'] }}» في {{ $d['label'] }} — {{ $d['why'] }}
                            </div>
                        @endforeach
                    @endif
                </div>
                <div class="kpiacts">
                    <a class="btn ghost xs" href="{{ route('kpis.index') }}?edit={{ $k['id'] }}#kpiform"
                       aria-label="تعديل المؤشر {{ $k['name'] }}">✏️ تعديل</a>
                    <form method="POST" action="{{ route('kpis.toggle', $k['id']) }}">@csrf
                        <button class="btn ghost xs" aria-label="{{ $k['active'] ? 'إيقاف' : 'تشغيل' }} المؤشر {{ $k['name'] }}">
                            {{ $k['active'] ? '⏸ إيقاف' : '▶️ تشغيل' }}
                        </button>
                    </form>
                    @if ($i > 0)
                        <form method="POST" action="{{ route('kpis.move', $k['id']) }}">@csrf
                            <input type="hidden" name="dir" value="up">
                            <button class="btn ghost xs" aria-label="رفع {{ $k['name'] }}" title="ارفعه في الترتيب">↑</button>
                        </form>
                    @endif
                    @if ($i < count($kpis) - 1)
                        <form method="POST" action="{{ route('kpis.move', $k['id']) }}">@csrf
                            <input type="hidden" name="dir" value="down">
                            <button class="btn ghost xs" aria-label="خفض {{ $k['name'] }}" title="اخفضه في الترتيب">↓</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('kpis.destroy', $k['id']) }}"
                          data-confirm="حذف المؤشر نهائياً؟ «إيقاف» يُخفيه ويُبقي معادلته.">
                        @csrf @method('DELETE')
                        <button class="btn ghost xs" aria-label="حذف المؤشر {{ $k['name'] }}">🗑 حذف</button>
                    </form>
                </div>
            </article>
        @endforeach
    </div>
@else
    <p class="pe-none">لا مؤشرات بعد — ابنِ أول مؤشر أدناه 👇</p>
@endif

@if ($aiKpi && ((string) setting('ai.kpi_insights', '0') === '1' || $insights || $ideas))
    {{-- مؤشّراتٌ ذكيّة (docs/ai-hub/47 §العمود هـ): أهدافٌ مقترحةٌ لمؤشّراتٍ على هدفها، ومؤشّراتٌ ناقصة — الرقمُ الفعليّ لا يُمسّ --}}
    @php $onIns = collect($rows)->filter(fn ($x) => ! in_array($x['health'], ['off', 'dead'], true) && isset($insights[$x['id']])
        && ($insights[$x['id']]->target ?? null) && ! ($insights[$x['id']]->target_decision ?? null)); @endphp
    <div class="card" data-kpi-ai>
        <h3 class="cardtitle">🤖 تحليل الذكاء للمؤشّرات
            @if ($org)
            <form method="POST" action="{{ route('kpis.aiRefresh') }}" style="display:inline">@csrf
                <button class="btn ghost xs" title="يفسّر المؤشّراتِ خارج هدفها، ويقترح أهدافاً واقعيّةً ومؤشّراتٍ ناقصة">🔄 حلّل الآن</button>
            </form>
            @endif
        </h3>
        <div class="sub">القيمةُ الفعليّة محسوبةٌ من البيانات ولا تُعدَّل — الذكاءُ يفسّرها ويقترح الهدفَ والإجراء.</div>
        @foreach ($onIns as $x)
            <div style="margin-top:8px"><b>{{ $x['name'] }}</b>
                @include('kpis._ai_insight', ['ins' => $insights[$x['id']], 'kpiId' => $x['id'], 'onlyTarget' => true])</div>
        @endforeach
        @if ($ideas)
            <div style="margin-top:10px"><b>💡 مؤشّراتٌ ناقصةٌ مقترحة</b> <span class="sub">— ابنِ ما يناسبك منها في الباني أدناه</span>
                <ul>@foreach ($ideas as $idea)<li><b>{{ $idea['name'] }}</b> <span class="sub">({{ hub_mod($idea['module'])['label'] ?? $idea['module'] }})</span> — {{ $idea['why'] }}@foreach ((array) ($idea['notes'] ?? []) as $note)<div class="sub"><span class="bdg wn">تنبيه من Hub</span> {{ $note }}</div>@endforeach</li>@endforeach</ul>
            </div>
        @endif
    </div>
@endif

@if (count($off))
    <section class="pe-off">
        <h3>خارج الهدف — وما لا يُقاس معه</h3>
        <p class="sub"><b>الانحراف</b> = القيمة − الهدف بإشارة الاتجاه: السالبُ خلف الهدف دائماً.</p>
        <div class="tblwrap"><table class="tbl">
            <thead><tr><th scope="col">المؤشّر</th><th scope="col">المالك</th><th scope="col">الدورة</th>
                <th scope="col">القيمة / الهدف</th><th scope="col">الانحراف</th>
                <th scope="col">الحالة</th><th scope="col">المعالجة</th></tr></thead>
            <tbody>
            @foreach ($off as $k)
                <tr>
                    <td><b>{{ $k['name'] }}</b>
                        <div class="sub">🧮 {{ $k['explain'] }}</div>
                        @foreach ($k['dead'] as $d)
                            <div class="sub" style="color:var(--watch)">
                                ⚠️ فلترٌ لا يطابق السجل: «{{ $d['status'] }}» في {{ $d['label'] }} — {{ $d['why'] }}
                            </div>
                        @endforeach
                        @include('kpis._ai_insight', ['ins' => $insights[$k['id']] ?? null, 'kpiId' => $k['id']])
                    </td>
                    <td class="sub">{{ $k['owner'] ?: '—' }}</td>
                    <td class="sub">{{ $k['period'] ?: '—' }}</td>
                    <td class="mono">{{ $k['value'] === null ? '—' : $num($k['value'], $k) }}
                        / {{ $k['target'] === null ? '—' : $num($k['target'], $k) }}</td>
                    <td class="mono {{ ($k['variance'] ?? 0) < 0 ? 'txt-bad' : '' }}">
                        {{ $k['variance'] === null ? '—' : ($k['variance'] > 0 ? '+' : '') . $num($k['variance'], $k) }}
                        @if ($k['variance_pct'] !== null)<span class="sub">({{ $k['variance_pct'] }}٪)</span>@endif
                    </td>
                    <td><span class="bdg {{ $healthTone[$k['health']] ?? '' }}">{{ $k['health_label'] }}</span></td>
                    <td>
                        @if ($canRemediate)
                            <form method="POST" action="{{ route('remediation.store') }}">@csrf
                                <input type="hidden" name="kind" value="kpi">
                                <input type="hidden" name="ref" value="{{ $k['id'] }}">
                                <button class="btn ghost xs" title="تفتح مهمّةً واحدةً لهذا المؤشّر — والنقرة الثانية تُعيدك إليها">🛠 مهمّة معالجة</button>
                            </form>
                        @else
                            <span class="sub">—</span>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
@elseif (count($rows))
    <p class="pe-none">✅ لا مؤشّر خارج هدفه الآن — وكلُّ فلترٍ يطابق سجلّ وحدته.</p>
@endif

{{-- ═══ «لا مؤشّرَ بلا إعداد» ═══
     شاشةٌ تعرض «—» في خانةِ الهدفِ والدورةِ والمالك تبدو عاملةً وهي لا تُحاسِب
     أحداً على شيء: مؤشّرٌ بلا هدفٍ لا يُحكم عليه، وبلا مالكٍ لا يُسأل عنه أحد،
     وبلا دورةٍ لا يُعرف أرصيدٌ قائمٌ هو أم تدفّقٌ على مدّة. فالنقصُ يُقال هنا
     صراحةً بجانب طريقِ سدِّه، لا يُترك «—» صامتاً في جدول. --}}
@php
    $needCfg = collect($rows)->filter(fn ($r) => ! empty($r['missing']))->values();
    $noOwner = collect($rows)->where('needs_owner', true)->count();
@endphp
@if ($needCfg->count() || $noOwner)
    <div class="card">
        <h3 class="cardtitle">🧩 مؤشّراتٌ ناقصةُ الإعداد <span class="bdg wn">{{ $needCfg->count() }}</span></h3>
        @if ($noOwner)
            {{-- **القرارُ للإنسان — والعونُ عليه واجبُ النظام.** إحدى وخمسون قائمةً
                 منسدلةً فارغةً ليست قراراً، هي عبء: تُفتَح فتُغلَق، ويبقى «خارج
                 الهدف» بلا من يُسأل. فيُعرَض **المرشَّحُ ودليلُه**، ويبقى الاعتمادُ
                 نقرةً واعية — لا إسنادَ يقع بمجرّد فتحِ الشاشة. --}}
            @php
                $sg = collect($suggest ?? []);
                $strong = $sg->where('confidence', 'strong')->count();
            @endphp
            <div class="sub" style="margin-bottom:8px">
                👤 <b>{{ $noOwner }}</b> مؤشّراً بلا مالك — و«خارج الهدف» لا تصير فعلاً حتى يُعرف مَن يُسأل.
                @if ($strong)
                    <br>ومن أثرِ العملِ الحقيقيّ: <b class="ok">{{ $strong }}</b> منها له
                    <b>مرشَّحٌ مؤكَّد</b> — يُعتمَد بنقرة.
                @endif
            </div>
            @if ($strong)
                <form method="POST" action="{{ route('kpis.adoptAll') }}" style="margin-bottom:10px"
                      data-confirm="اعتمادُ {{ $strong }} مرشَّحاً مؤكَّداً؟ لا يُمَسّ مؤشّرٌ له مالكٌ سلفاً، ولا مرشَّحٌ دليلُه ضعيف.">
                    @csrf
                    <button class="btn xs">👥 اعتمد المرشَّحين المؤكَّدين ({{ $strong }})</button>
                </form>
            @endif
        @endif
        @if ($needCfg->count())
        <div class="sub" style="margin-bottom:8px">
            لضبطِ الأهدافِ الناقصةِ على <b>خطِّ أساسٍ مقيسٍ من بياناتك</b> (لا رقمٍ مخترَع):
            <code class="mono">php artisan hub:kpis-baseline</code> — ولا يمسّ هدفاً معلَناً، ولا مؤشّراً فلترُه ميّت،
            ولا يُثبّت صفرَ الفراغِ هدفاً.
        </div>
        <div class="tblwrap"><table class="tbl">
            <thead><tr><th scope="col">المؤشّر</th><th scope="col">النوع</th><th scope="col">ما ينقصه</th></tr></thead>
            <tbody>
            @foreach ($needCfg as $k)
                <tr>
                    <td><b>{{ $k['name'] }}</b></td>
                    <td class="sub">{{ $k['kind_label'] }}</td>
                    <td class="sub">{{ implode(' · ', $k['missing']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
    </div>
@endif

{{-- الباني: هو نفسه شاشة التعديل — نموذجٌ واحد لا يفترق سلوكه --}}
<div class="pe-builder" id="kpiform">
    <h3>{{ $editing ? '✏️ تعديل «' . $editing->name . '»' : '➕ مؤشر جديد' }}</h3>
    @if ($editing)
        <div class="sub" style="margin-bottom:8px">
            تعدّل مؤشراً قائماً — الحفظ يُبقي معرّفه وترتيبه ومكانه في اللوحات.
            <a class="lnk" href="{{ route('kpis.index') }}">إلغاء التعديل وبدء مؤشرٍ جديد</a>
        </div>
    @endif
    <form method="POST" action="{{ $editing ? route('kpis.update', $editing->id) : route('kpis.store') }}">
        @csrf
        @if ($editing)@method('PUT')@endif
        <div class="fg">
            <div class="fld"><label for="k-name">اسم المؤشر <b class="req">*</b></label>
                <input class="inp" id="k-name" name="name" required maxlength="190" placeholder="نسبة تحصيل الفواتير"
                       value="{{ old('name', $editing->name ?? '') }}"></div>
            <div class="fld"><label for="k-unit">وحدة العرض</label>
                <input class="inp" id="k-unit" name="unit" maxlength="30" placeholder="٪ / د.ك / عدد"
                       value="{{ old('unit', $editing->unit ?? '') }}"></div>
            <div class="fld"><label for="k-target">الهدف (اختياري)</label>
                <input class="inp ltr" id="k-target" name="target" type="number" step="any"
                       value="{{ old('target', $editing->target ?? '') }}"></div>
            <div class="fld"><label for="k-good">الأفضل</label>
                <select class="inp" id="k-good" name="good">
                    <option value="up" @selected(($editing->good ?? 'up') === 'up')>الأعلى أفضل ↑</option>
                    <option value="down" @selected(($editing->good ?? '') === 'down')>الأقل أفضل ↓</option>
                </select></div>
            {{-- (WP-8.5) المالكُ والدورة: «خارج الهدف» لا تصير فعلاً حتى يُعرف
                 مَن يُسأل وعلى أيّ مدىً يُقاس --}}
            <div class="fld"><label for="k-owner">مالك المؤشر</label>
                <select class="inp" id="k-owner" name="owner_id">
                    <option value="">— بلا مالك —</option>
                    @foreach ($people as $p)
                        <option value="{{ $p->id }}" @selected(old('owner_id', $editing->owner_id ?? '') === $p->id)>{{ $p->name }}</option>
                    @endforeach
                </select></div>
            <div class="fld"><label for="k-period">الدورة</label>
                <input class="inp" id="k-period" name="period" maxlength="20" placeholder="شهري / ربع سنوي / سنوي"
                       value="{{ old('period', $editing->period ?? '') }}">
                <div class="sub" style="font-size:12px">تُملأ من نوع المؤشّر إن تركتَها — «لحظي» للعدّ و«شهري» للنسب والمبالغ</div></div>
            {{-- **نسبُ الهدف**: رقمٌ بلا سندٍ يُحاسَب به فريق. و«خطُّ الأساس»
                 لا يُختار هنا — هو قياسٌ يضبطه `php artisan hub:kpis-baseline`. --}}
            <div class="fld"><label for="k-basis">نسبُ الهدف</label>
                <select class="inp" id="k-basis" name="target_basis">
                    <option value="manual" @selected(old('target_basis', $editing->target_basis ?? 'manual') !== 'policy')>تقديرٌ مبدئيّ</option>
                    <option value="policy" @selected(old('target_basis', $editing->target_basis ?? '') === 'policy')>التزامٌ معلَن</option>
                </select>
                @if (($editing->target_basis ?? '') === 'baseline')
                    <div class="sub" style="font-size:12px">الهدفُ الحاليُّ <b>خطُّ أساسٍ مقيس</b> — ولن يتغيّر نسبُه ما دام الرقمُ كما هو.</div>
                @endif</div>
            <div class="fld" style="flex:1 1 100%"><label for="k-tnote">سندُ الهدف (اختياري)</label>
                <input class="inp" id="k-tnote" name="target_note" maxlength="300"
                       placeholder="قرارُ مجلسِ الإدارة ٢٠٢٦-٠٣ · أو: متوسّطُ القطاع"
                       value="{{ old('target_note', $editing->target_note ?? '') }}"></div>
        </div>

        <div class="eq">
        <section><h4>المقياس الأول <b class="req">*</b></h4>
        @include('kpis._metric', ['p' => 'a', 'catalog' => $catalog, 'figures' => $figures, 'sel' => $selA])</section>

        <section class="op"><h4>العملية</h4>
        <select class="inp" name="combine" id="k-combine" aria-label="العملية بين المقياسين" data-toggle-display="#bwrap" data-hide-value="none">
            @foreach (['none' => 'لا شيء — المقياس الأول وحده',
                       'ratio_pct' => 'نسبة مئوية: الأول ÷ الثاني × ١٠٠',
                       'ratio' => 'نسبة: الأول ÷ الثاني',
                       'diff' => 'الفرق: الأول − الثاني',
                       'sum' => 'المجموع: الأول + الثاني'] as $v => $lbl)
                <option value="{{ $v }}" @selected($combine === $v)>{{ $lbl }}</option>
            @endforeach
        </select></section>

        <section id="bwrap" @style(['display:none' => $combine === 'none'])>
            <h4>المقياس الثاني</h4>
            @include('kpis._metric', ['p' => 'b', 'catalog' => $catalog, 'figures' => $figures, 'sel' => $selB])
        </section>
        </div>

        <div class="toolbar" style="margin-top:12px">
            <button class="btn p">{{ $editing ? '💾 احفظ التعديل' : '💾 أضف المؤشر' }}</button>
            @if ($editing)<a class="btn ghost" href="{{ route('kpis.index') }}">إلغاء</a>@endif
        </div>
        @if ($errors->any())<div class="err">{{ $errors->first() }}</div>@endif
    </form>
</div>

<details class="pe-how"><summary>أمثلةٌ وقواعد</summary><p>
        <b>مثال:</b> «نسبة تحصيل الفواتير» = مجموع «المدفوع» في المالية ÷ مجموع «الإجمالي» × ١٠٠، الوحدة ٪، الهدف ٩٠، الأعلى أفضل.<br>
        <b>مثال:</b> «مشاريع قيد التنفيذ» = عدد المشاريع بحالة «قيد التنفيذ».<br>
        ⏸ <b>إيقاف لا حذف:</b> المؤشر الموسمي يُوقَف فيختفي من اللوحات وتبقى معادلته هنا لموسمه القادم.<br>
        ⚠️ القيمة تحترم صلاحياتك ونطاق مشاريعك — كل مستخدم يرى المؤشر محسوباً على ما يخصه.</p></details>
@endsection
