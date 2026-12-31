@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', $def['label'] . ' — عرض')
@section('content')
<span data-recent data-title="{{ $def['label'] }}: {{ \Illuminate\Support\Str::limit(FieldMask::title($module, $row) ?: $row->id, 28) }}" hidden></span>

{{-- ═ ترويسة السجل الموحدة: مسارٌ ← هوية ← حالة ← إجراءات — تشريحُ صفحةِ سجلٍّ مؤسسي ═ --}}
@php
    $look = hub_mod_look($module);
    // ما يُطبع هنا وفي البطاقات المخصّصة: نسخةٌ بلا قيم المحجوب. و`$full` للحساب وحدَه لا للطباعة
    $seen = FieldMask::rows($module, clone $row);
    $rDisp = FieldMask::title($module, $row) ?: (string) $row->id;
    $rStatus = ($def['status'] ?? null) ? ($seen->{$def['status']} ?? null) : null;
@endphp
<header class="rechead" style="--mh:{{ $look['color'] }}">
    <nav class="crumbs" aria-label="مسار التنقل">
        <a href="{{ route('m.index', $module) }}">{{ $def['label'] }}</a>
        <span aria-hidden="true">‹</span>
        <b>{{ \Illuminate\Support\Str::limit($rDisp, 44) }}</b>
    </nav>
    <div class="rh-row">
        <span class="mhico" aria-hidden="true">{{ $look['icon'] }}</span>
        <div class="rh-id">
            <h2>{{ \Illuminate\Support\Str::limit($rDisp, 70) }}</h2>
            <div class="rh-meta">
                @if ($row->trashed())<span class="bdg bad">🗑 في السلة</span>
                @elseif ($rStatus)<span class="bdg {{ hub_tone($rStatus) }}">{{ $rStatus }}</span>@endif
                <span class="sub">نسخة {{ $row->version ?? 1 }}</span>
                <span class="sub">حُدّث {{ optional($row->updated_at)->diffForHumans() }}</span>
            </div>
        </div>
        <div class="spacer"></div>
        <div class="rh-acts">
            @includeWhen(! $row->trashed(), 'partials.ask_about', ['module' => $module, 'id' => $row->id])
            @if ($module === 'hr')
                <a class="btn ghost sm" href="{{ route('portal.employee', $row->id) }}">🗂️ الملف الشامل</a>
            @endif
            @if ($module === 'apps')
                <a class="btn ghost sm" href="{{ route('apps.center', $row->id) }}">📱 مركز التطبيق</a>
            @endif
            @if (in_array($module, ['requests', 'feats', 'tasks', 'changes', 'code', 'deploys', 'incidents'], true))
                <a class="btn ghost sm" href="{{ route('trace', [$module, $row->id]) }}">🧵 خيط التتبع</a>
            @endif
            @if ($module === 'clients')
                <a class="btn ghost sm" href="{{ route('journey', $row->id) }}">🧭 رحلة العميل</a>
            @endif
            {{-- (الطور H · WP-H.2 · §63) روابطُ علاقاتٍ من كل صفحة: إسقاطُ السجل في
                 مستكشف العلاقات. محجوبٌ عمّن نافذتُه نافذةُ عميل (حسابُ عميلٍ أو
                 معزولٌ بعملاء) — المسارُ نفسُه يردّهما ٤٠٤ والزرُّ لا يَعِد بما يُرَدّ. --}}
            @if (! hub_is_client(auth()->user()) && hub_client_ids() === null)
                <a class="btn ghost sm" href="{{ route('graph.explore', ['m' => $module, 'id' => $row->id]) }}">🕸️ افتح في المستكشف</a>
            @endif
            @if (hub_can(auth()->user(), $module, 'a'))
                <a class="btn ghost sm" href="{{ route('m.create', [$module, 'from' => $row->id]) }}">⎘ نسخ كسجل جديد</a>
            @endif
            @if (hub_can(auth()->user(), $module, 'e') && ! $row->trashed() && ! \App\Support\Platform\Modules\RecordDesk::settled($module, $row))
                <a class="btn p sm" href="{{ route('m.edit', [$module, $row->id]) }}">تعديل</a>
            @endif
        </div>
    </div>
</header>

@php $heroFace = \App\Support\Platform\Modules\Face::MAP[$module][0] ?? null; $heroWide = in_array($heroFace, \App\Support\Platform\Modules\Face::WIDE, true);
    // الموافقةُ لها ورقتُها وختمُها؛ وقشراتُ 360 تأخذ شكلَها عريضاً فوق تبويباتها
    $heroShow = $heroFace && $module !== 'approvals' && ! hub_is_client(auth()->user()); @endphp
{{-- التزامُ شركةٍ تُحسب حالتُها من الدليل: حكمُه ودليلُه قبل ما كُتب فيه. ولا يظهر لغيرها --}}
@includeWhen(isset(\App\Support\Insights\Duties\DutyBook::SOURCES[$module]), 'compliance._proof')
@if ($heroShow && $heroWide)@include('modules.faces._hero')@endif
@include('partials.record_status')

{{-- ═ جسم السجل: عمودان — التدفق الرئيسي، وسِكّة جانبية لاصقة للسياق ═ --}}
<div class="rec">
    <div class="rec-main">
        @if ($module === 'approvals')
            @include('partials.approval_exec')
        @endif
        @if ($module === 'quotes')
            @include('partials.quote_actions')
        @endif
        @if ($module === 'purchases')
            @include('partials.purchase_actions')
        @endif
        @if ($module === 'fin')
            @include('partials.fin_actions')
        @endif
        @if ($module === 'stockmv')
            @include('partials.stockmv_actions')
        @endif
        {{-- عقدٌ له وثيقة: الوثيقةُ ومراحلُها أولاً، وبياناتُه تحتها --}}
        @php $ctDoc = $module === 'contracts' && hub_can(auth()->user(), 'contracts', 'v') && \App\Models\SignRequest::where('contract_id', $row->id)->exists(); @endphp
        @if ($ctDoc)@include('partials.esign_card')@endif
        {{-- اقتراحاتُ الذكاء المفتوحة على هذا السجلّ — لمن يملك قرارَها وحدَه (ProposalService::openFor) --}}
        @php $aiProps = \App\Support\Ai\Proposals\ProposalService::openFor(auth()->user(), $module, (string) $row->id, 5); $wfPanel = null; @endphp
        {{-- مسودةُ موظفٍ رقميٍّ تنتظر قرارَ القارئ تسبق حقولَ المهمّة، واقتراحُها تحتها --}}
        @if ($module === 'tasks')
            @php $wfPanel = \App\Support\Ai\Workforce\Board::panel(auth()->user(), $row);
                [$wfFollow, $aiProps] = $aiProps->partition(fn ($p) => $p->kind === \App\Support\Ai\Workforce\FollowUp::KIND);
                $wfPanel['first'] = $wfPanel['first'] || $wfFollow->isNotEmpty(); @endphp
            @includeWhen($wfPanel['first'], 'ai.workforce._task', ['w' => $wfPanel, 'follow' => $wfFollow])
        @endif
        {{-- القطعةُ وبياناتُها أولاً، ثم بطاقاتُ الوحدة. والقشراتُ الثلاثُ تعرض بياناتها داخل تبويباتها --}}
        @unless (in_array($module, ['projects', 'stations', 'assets'], true))
        <div class="recbody {{ $heroShow && ! $heroWide ? 'obj' : '' }}">
            @if ($heroShow && ! $heroWide)<div class="rec-obj">@include('modules.faces._hero')</div>@endif
            <div class="card recdata" style="--mh:{{ $look['color'] }}">
                <h3 class="cardtitle">البيانات</h3>
                @include('partials.record_fields')
            </div>
        </div>
        @endunless
        @if ($module === 'tickets')
            @include('partials.ticket_sla')
        @endif
        @if ($module === 'contracts' && ! $ctDoc && hub_can(auth()->user(), 'contracts', 'v'))
            @include('partials.esign_card')
        @endif
        {{-- حسابُ النظام يُفتح من ملفّ صاحبه لا من شاشةٍ أخرى يجب أن تُعرَف --}}
        @if ($module === 'hr')
            @include('partials.staff_account_card')
        @endif
        {{-- الإقرار الموثَّق — يظهر للوحدات المسجَّلة في config/hub_acks.php وحدها --}}
        @include('partials.acks')
        @foreach ($aiProps as $p)
            @include('ai.proposals._item', ['p' => $p, 'ev' => \App\Support\Ai\Proposals\ProposalService::evidenceFor(auth()->user(), $p)])
        @endforeach
        {{-- v2.123: خطاف مساحة عمل مخصصة للوحدة — لا أثر على وحدة بلا ملف مخصص.
             (Work OS · الطور D · WP-D.2 · §11) المشاريعُ تملك قشرةَ تبويبات: مركزُ
             قيادةٍ يُجمّع البطاقاتِ ويُلبِس البياناتِ والملفَّ والخطَّ الزمنيَّ والغرفَ
             في تبويبات — فيُدار جسدُها كلُّه هناك، لا مكرَّراً أسفلَ القشرة. --}}
        @includeIf('modules.custom.' . $module, ['row' => $seen, 'full' => $row])

        {{-- (الكيان 360) قشرةُ تبويباتٍ تملك جسدَها كلَّه: المشروعُ والمحطةُ والأصلُ 360
             تُدير البياناتِ والملفَّ والنقاطَ والأبناءَ والخطَّ والنقاشَ في تبويباتها،
             فلا تُكرَّر أسفلَ القشرة (نمطُ المشروع 360 · §40). --}}
        @unless (in_array($module, ['projects', 'stations', 'assets'], true))
        {{-- ملف الكيان: الوثائق المتعارف عليها — ما يوجد وما ينقص وما ينتهي --}}
        @include('partials.dossier')
        {{-- (§15) النقاطُ الطرفيّة المرتبطة — أصلٌ/موظفٌ/محطّة؛ داخليٌّ + منطَّقٌ + صادق --}}
        @include('partials.endpoint_devices')
        @include('partials.record_list', ['children' => $children, 'ownerId' => $row->id])
        @include('partials.timeline', ['timeline' => $timeline])
        @include('partials.comments', ['cModule' => $module, 'cRecordId' => $row->id, 'comments' => $comments, 'users' => $cUsers])
        @endunless
    </div>

    <aside class="rec-rail">
        {{-- بطاقاتُ أودو (إيراداتٌ ومبيعاتُ قنوات) اقتصادٌ داخليّ — تُحجب عن حساب
             العميل ولو بلغ الشاشةَ (Work OS · الطور D · §9: لا مالية للعميل). --}}
        @if (in_array($module, ['projects', 'companies', 'clients'], true) && ! ($module === 'projects' && hub_is_client(auth()->user())))
            @include('partials.odoo_card')
        @endif
        {{-- مبيعات قنوات البيع (ترنديول/أمازون/نون/المتجر) من أودو — للمشاريع الداخلية --}}
        @if ($module === 'projects' && ! hub_is_client(auth()->user()))
            @include('partials.odoo_channels_card')
        @endif
        @if (in_array($module, ['clients', 'companies', 'hr', 'suppliers', 'recruit', 'projects',
                                'approvals', 'decisions', 'policies', 'policyacks', 'assets'], true) && hub_can(auth()->user(), 'contracts', 'v'))
            @include('partials.esign_linked')
        @endif
        @include('partials.attachments', ['aModule' => $module, 'aRecordId' => $row->id])
        {{-- المساعدُ التنفيذيّ (خارطةُ الذكاء · المرحلة ٣): مسودةٌ ثمّ تأكيد — يظهر لمن يملك المساعدَ والهدف --}}
        @if (! $row->trashed())
            @include('partials.assist_card', ['aModule' => $module, 'aRecordId' => $row->id])
        @endif
        @if ($versions->count() > 1)
            @php $verShut = \App\Support\Platform\Modules\VersionRestore::refusal($row) !== null; @endphp
            <div class="card">
                <h3 class="cardtitle">🕐 سجل الإصدارات</h3>
                @foreach ($versions as $v)
                    <div class="vrow">
                        <span class="n">{{ $v->version }}</span>
                        <span class="mono sub">{{ optional($v->created_at)->format('Y-m-d H:i') }}</span>
                        <span class="sub">{{ $verUsers[$v->changed_by] ?? '—' }}</span>
                        <span class="spacer"></span>
                        @if (! $loop->first && ! $verShut && hub_can(auth()->user(), $module, 'e') && ! $row->trashed() && ! \App\Support\Platform\Modules\RecordDesk::settled($module, $row))
                            <form method="POST" action="{{ route('m.version.restore', [$module, $row->id, $v->version]) }}" class="inline" data-confirm="استعادة النسخة {{ $v->version }}؟ الحالية تُحفظ قبلها.">
                                @csrf<button class="btn ghost xs">استعادة</button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
        @include('partials._record_reads', ['reads' => \App\Support\Access\RecordReads::of(auth()->user(), $module, (string) $row->id)])
        {{-- بطاقة الأثر: من أين جاء السجل ومتى — كانت غارقة وسط الحقول --}}
        <div class="card meta">
            <div class="mrow"><span>أُنشئ</span><b class="mono">{{ optional($row->created_at)->format('Y-m-d H:i') }}</b></div>
            <div class="mrow"><span>آخر تعديل</span><b class="mono">{{ optional($row->updated_at)->format('Y-m-d H:i') }}</b></div>
            <div class="mrow"><span>النسخة</span><b class="mono">{{ $row->version ?? 1 }}</b></div>
        </div>
    </aside>
</div>
@endsection
