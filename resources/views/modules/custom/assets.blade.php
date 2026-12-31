@use('App\Support\Platform\Modules\FieldMask')
{{-- مركزُ الأصل 360 (الكيان 360 · §28–39) — قشرةُ تبويباتٍ فوق المصادر القائمة، بفصلٍ
     صريحٍ **الحائز ≠ المحطة ≠ تخصيصُ المشروع** (§30): النظرة · العهدة · المحطة+تاريخ ·
     المشاريع · التقنية · الجرد · الدورة · النشاط. **تجميعٌ لا محرّكٌ ثانٍ:** الكتابةُ عبرَ
     `Custody`/`AssetProjectService` فقط. الأصولُ داخليّة (لا عميل — البوّابةُ تردّه ٤٠٤). --}}
@php
    $u = auth()->user();
    $as360 = new \App\Support\Assets\Asset360;
    $asOv = $as360->overview($row, $u);
    $asStationHist = $as360->stationHistory($row, $u);
    $asLife = $as360->lifecycle($row, $u);   // `$row` بلا المحجوب: ما غاب عنه غاب عن الحساب
    $asCur = setting('app.currency', 'د.ك');

    // الهويّةُ الموحّدة (باركود + طراز + معرّفات)
    $aiIds = \App\Support\Security\Identity::of('assets', $row->id)->reject(fn ($i) => FieldMask::hidden('assets',
        match ($i->kind) { 'serial' => 'serial', 'tag' => 'tag', 'lyn', 'alias' => 'code', default => [] }));
    $aiProduct = $row->product_id ? FieldMask::rows('products', \App\Models\Product::find($row->product_id)) : null;
    $aiBar = filled($row->code) ? \App\Support\Documents\Barcode::svg((string) $row->code, 38) : null;

    $asTabs = array_values(array_filter([
        ['overview', 'النظرة'],
        ['custody', 'العهدة'],
        hub_can($u, 'stations', 'v') ? ['station', 'المحطة'] : null,
        (! hub_is_client($u) && hub_can($u, 'projects', 'v')) ? ['projects', 'المشاريع'] : null,
        ['technical', 'التقنية'],
        hub_can($u, 'assets', 'v') ? ['inventory', 'الجرد'] : null,
        ['lifecycle', 'الدورة'],
        ['activity', 'النشاط'],
    ]));
    $asFirst = $asTabs[0][0];
@endphp

<div class="wq-as" data-cc-as>
    <nav class="wq-rail" aria-label="أقسام الأصل">
        @foreach ($asTabs as [$asK, $asLbl])
            <a class="tab {{ $asK === $asFirst ? 'on' : '' }}" href="#cca-{{ $asK }}"
               data-castab="{{ $asK }}" @if ($asK === $asFirst) aria-current="page" @endif>{{ $asLbl }}</a>
        @endforeach
    </nav>

    {{-- ═══════════ ① النظرة ═══════════ --}}
    <section id="cca-overview" data-capanel="overview" class="ccpanel {{ $asFirst === 'overview' ? 'on' : '' }}">
        @include('partials.cc.kpis', ['items' => array_values(array_filter([
            ['label' => 'الحالة', 'value' => FieldMask::text('assets', 'status', $row->status ?: '—'), 'tone' => hub_tone($row->status ?? '')],
            {{-- «بلا حائز» تُقال فقط حين لا حائزَ فعلاً — الاسمُ المحجوبُ بصلاحيّات HR يُقال حجبُه لا عدمُه (الجولة 1 · F2) --}}
            ['label' => 'الحائزُ الحاليّ',
             'value' => $asOv['holder_masked'] ? FieldMask::TEXT : ($asOv['holder'] ?: (($asOv['holder_hidden'] ?? false) ? 'مُسلَّمة — الاسم محجوب' : 'بلا حائز')),
             'tone' => $asOv['holder'] ? 'ok' : (($asOv['holder_hidden'] ?? false) ? 'wn' : 'g'),
             'hint' => ($asOv['holder_hidden'] ?? false)
                 ? 'الأصل بيد موظّف؛ اسمُه يتطلّب صلاحيّة عرض الموارد البشرية'
                 : 'عهدة — مَن بيده الآن (≠ محطة ≠ مشروع)'],
            $asOv['station_masked'] ? ['label' => 'المحطة', 'value' => FieldMask::TEXT, 'hint' => 'المقعدُ الفيزيائيّ'] : null,
            $asOv['station'] !== null ? ['label' => 'المحطة', 'value' => $asOv['station'] ?: '—', 'hint' => 'المقعدُ الفيزيائيّ'] : null,
            $asOv['projects'] !== null ? ['label' => 'مشاريعُ نشطة', 'value' => $asOv['projects'], 'hint' => 'تخصيصٌ لا عهدة'] : null,
            $asOv['endpoint'] ? ['label' => 'نقطةٌ طرفية', 'value' => \Illuminate\Support\Str::limit($asOv['endpoint']['hostname'] ?? '—', 16), 'tone' => 'g'] : null,
            $asOv['inventory'] ? ['label' => 'آخرُ جرد', 'value' => substr((string) ($asOv['inventory']['last_at'] ?? $asOv['inventory']['verdict']), 0, 10) ?: '—'] : null,
        ]))])

        <div class="card" style="--mh:{{ hub_mod_look($module)['color'] }}">
            <h3 class="cardtitle">البيانات</h3>
            @include('partials.record_fields')
        </div>
    </section>

    {{-- ═══════════ ② العهدة (custody_card — الحائزُ والحالةُ والتصاريحُ والسجلّ) ═══════════ --}}
    <section id="cca-custody" data-capanel="custody" class="ccpanel {{ $asFirst === 'custody' ? 'on' : '' }}">
        @include('partials.custody_card')
    </section>

    {{-- ═══════════ ③ المحطة (منفصلةٌ عن العهدة §32 + تاريخُ الوضع §33) ═══════════ --}}
    @if (hub_can($u, 'stations', 'v'))
        <section id="cca-station" data-capanel="station" class="ccpanel {{ $asFirst === 'station' ? 'on' : '' }}">
            <div class="wq-geo"><span class="wq-pin {{ $row->station_id ? 'on' : '' }}" aria-hidden="true"><i></i></span><div><h3>المحطة الحاليّة</h3>
                <p>@if ($row->station_id)<a href="{{ route('m.show', ['stations', $row->station_id]) }}">{{ $asOv['station'] ?: '—' }}</a>@else {{ $asOv['station_masked'] ? 'المحطة ' . FieldMask::TEXT : 'بلا محطة' }} @endif</p>
                <p class="wq-nil">مقعدُ الأصلِ الفيزيائيّ، وتغييرُه لا يغيّر الحائزَ ولا المشاريع.</p></div></div>
            @if ($asStationHist->isNotEmpty())
                <section class="wq-box"><h4>تاريخُ محطاتِ الأصل</h4>
                    <ol class="wq-way">@foreach ($asStationHist as $h)<li class="{{ $loop->first ? 'done' : '' }}"><b>{{ $h->action }} <a href="{{ route('m.show', ['stations', $h->station_id]) }}">{{ $h->station_code }}</a></b><small>{{ $h->actor_name ?? '—' }}، <bdi class="mono">{{ $h->at ? substr((string) $h->at, 0, 16) : '—' }}</bdi></small></li>@endforeach</ol></section>
            @else
                <div class="wq-nil">{{ $asOv['station_masked'] ? 'تاريخُ المحطات ' . FieldMask::TEXT . '.' : 'لا تاريخَ محطاتٍ مسجَّلٌ لهذا الأصل.' }}</div>
            @endif
        </section>
    @endif

    {{-- ═══════════ ④ المشاريع (تخصيصٌ لا عهدة · §34) — محروسٌ خادميّاً بـprojects:v (§16) ═══════════ --}}
    @if (! hub_is_client($u) && hub_can($u, 'projects', 'v'))
        <section id="cca-projects" data-capanel="projects" class="ccpanel {{ $asFirst === 'projects' ? 'on' : '' }}">
            @include('partials.asset_projects', ['row' => $full])
        </section>
    @endif

    {{-- ═══════════ ⑤ التقنية (النقطةُ الطرفيةُ الآمنة + الهويّةُ الموحّدة §35/§37) ═══════════ --}}
    <section id="cca-technical" data-capanel="technical" class="ccpanel {{ $asFirst === 'technical' ? 'on' : '' }}">
        @include('partials.endpoint_devices')
        @unless ($asOv['endpoint'] || FieldMask::hidden('assets', ['companyId', 'owner', 'status']))
            @php $asElig = $full->endpointIneligibleReason(); @endphp
            @if ($asElig)
                <div class="wq-say"><div>غيرُ مؤهّلٍ لنقطةٍ طرفية: {{ $asElig }}</div></div>
            @endif
        @endunless

        @if ($aiProduct || $aiIds->count() > 1 || $aiBar)
            <section class="wq-dna"><div>
                <small>الهوية الموحّدة</small>@if ($aiBar)<div class="wq-bar">{!! $aiBar !!}</div>@endif
                @if ($aiProduct)<p>الطراز <a href="{{ route('m.show', ['products', $aiProduct->id]) }}">{{ $aiProduct->name }}</a> <bdi class="mono">{{ $aiProduct->code }}</bdi>@if ($aiProduct->barcode) <bdi class="mono">GTIN {{ $aiProduct->barcode }}</bdi>@endif</p>
                @elseif (FieldMask::hidden('assets', 'productId'))<p class="wq-nil">الطراز {{ FieldMask::TEXT }}.</p>
                @elseif (hub_can($u, 'products', 'v'))<p class="wq-nil">لا طراز مربوطاً — اربط القطعة بمنتجها من حقل «المنتج (الطراز)».</p>@endif</div>
                @if ($aiIds->count() > 1)<dl>@foreach ($aiIds as $rid)
                    @continue($rid->kind === 'serial' && hub_masked('assets', 'serial'))
                    <div title="{{ $rid->source ?: '' }}"><dt>{{ \App\Support\Security\Identity::KINDS[$rid->kind] ?? $rid->kind }}</dt><dd class="mono"><bdi>{{ \Illuminate\Support\Str::limit($rid->value, 24) }}</bdi></dd></div>@endforeach</dl>@endif
            </section>
        @endif
    </section>

    {{-- ═══════════ ⑥ الجرد (§36) ═══════════ --}}
    @if (hub_can($u, 'assets', 'v'))
        <section id="cca-inventory" data-capanel="inventory" class="ccpanel {{ $asFirst === 'inventory' ? 'on' : '' }}">
            <section class="wq-box"><h4>حالةُ الجرد</h4>
                @if ($asOv['inventory'])
                    <dl class="wq-facts">@if ($asOv['inventory']['last_at'])<div><dt>آخرُ مسح</dt><dd class="mono">{{ substr((string) $asOv['inventory']['last_at'], 0, 16) }}</dd></div>@endif
                        @if ($asOv['inventory']['result'])<div><dt>نتيجةُ المسح</dt><dd>{{ $asOv['inventory']['result'] }}</dd></div>@endif
                        @if ($asOv['inventory']['verdict'])<div><dt>آخرُ حُكم</dt><dd>{{ $asOv['inventory']['verdict'] }}</dd></div>@endif</dl>
                    <p class="wq-nil"><a href="{{ route('inventory.center') }}">مركزُ الجرد</a></p>
                @else<p class="wq-nil">لا فحصَ جردٍ مسجَّلٌ لهذا الأصل بعد.</p>@endif
            </section>
        </section>
    @endif

    {{-- ═══════════ ⑦ الدورة (الإهلاكُ وتكلفةُ الملكية §38) ═══════════ --}}
    <section id="cca-lifecycle" data-capanel="lifecycle" class="ccpanel {{ $asFirst === 'lifecycle' ? 'on' : '' }}">
        @php
            $adPrice = (float) ($asLife['price'] ?? 0);
            $adLife = (int) ($asLife['life'] ?? 0);
            $adStart = $asLife['buy_date'] ? \Illuminate\Support\Carbon::parse($asLife['buy_date']) : null;
            $adMonths = ($adStart && $adLife > 0) ? min($adLife * 12, (int) $adStart->diffInMonths(now())) : null;
            $adMonthly = ($adPrice > 0 && $adLife > 0) ? $adPrice / ($adLife * 12) : null;
            $adBook = ($adMonthly !== null && $adMonths !== null) ? max(0, $adPrice - $adMonthly * $adMonths) : null;
            $adMaint = (float) ($asLife['maint_total'] ?? 0);
        @endphp
        <section class="wq-tank"><h3>الإهلاك وتكلفة الملكية والدورة</h3>
            @if ($adBook !== null)<div class="wq-vat" role="img" aria-label="بقي {{ round($adBook / $adPrice * 100) }}٪ من ثمنه"><i style="--v:{{ round($adBook / $adPrice * 100) }}%"></i><b>{{ round($adBook / $adPrice * 100) }}٪</b></div>@endif
            <dl class="wq-facts">
                @if ($adPrice > 0)<div><dt>سعر الشراء</dt><dd class="mono">{{ number_format($adPrice, 2) }} {{ $asCur }}</dd></div>@endif
                @if ($adBook !== null)<div><dt>القيمة الدفترية (قسط ثابت)</dt><dd class="mono">{{ number_format($adBook, 2) }} {{ $asCur }}</dd></div><div><dt>إهلاك شهري</dt><dd class="mono">{{ number_format($adMonthly, 2) }} × {{ $adMonths }} شهراً</dd></div>@endif
                @if ($adMaint > 0)<div class="{{ $adPrice > 0 && $adMaint >= $adPrice * 0.5 ? 'soon' : '' }}"><dt>إجمالي كلفة الصيانة</dt><dd class="mono">{{ number_format($adMaint, 2) }} {{ $asCur }}</dd></div>@endif
                @foreach (['warranty' => 'الضمان حتى', 'maint' => 'الصيانة القادمة', 'disposal' => 'الإخراج'] as $k => $t)@if ($asLife[$k])<div><dt>{{ $t }}</dt><dd class="mono">{{ substr((string) $asLife[$k], 0, 10) }}</dd></div>@endif @endforeach
            </dl>
            <p class="wq-nil">@if ($asLife['price'] === null)أرقامُ التكلفةِ محجوبةٌ عنك (field-mode).@elseif ($adPrice > 0 && $adBook === null && FieldMask::hidden('assets', ['buyDate', 'life']))الإهلاك {{ FieldMask::TEXT }}.@elseif ($adPrice > 0 && $adBook === null)أدخل «تاريخ الشراء» و«العمر الافتراضي» لحساب الإهلاك.@endif @if ($adPrice > 0 && $adMaint >= $adPrice * 0.5)صيانته بلغت {{ (int) round($adMaint / $adPrice * 100) }}٪ من سعره — راجع الاستبدال.@endif</p>
        </section>
    </section>

    {{-- ═══════════ ⑧ النشاط (الملفُّ + الأبناءُ + الخطُّ الزمنيّ + النقاش) ═══════════ --}}
    <section id="cca-activity" data-capanel="activity" class="ccpanel {{ $asFirst === 'activity' ? 'on' : '' }}">
        @include('partials.dossier')
        @include('partials.record_list', ['children' => $children, 'ownerId' => $row->id])
        @include('partials.timeline', ['timeline' => $timeline])
        @include('partials.comments', ['cModule' => $module, 'cRecordId' => $row->id, 'comments' => $comments, 'users' => $cUsers])
    </section>
</div>

<script @cspNonce>
    (function () {
        document.querySelectorAll('[data-cc-as]').forEach(function (box) {
            var tabs = box.querySelectorAll('[data-castab]');
            var panels = box.querySelectorAll('[data-capanel]');
            tabs.forEach(function (t) {
                t.addEventListener('click', function (e) {
                    e.preventDefault();
                    var key = t.getAttribute('data-castab');
                    tabs.forEach(function (x) {
                        var on = x === t;
                        x.classList.toggle('on', on);
                        if (on) { x.setAttribute('aria-current', 'page'); } else { x.removeAttribute('aria-current'); }
                    });
                    panels.forEach(function (p) { p.classList.toggle('on', p.getAttribute('data-capanel') === key); });
                });
            });
        });
    })();
</script>
