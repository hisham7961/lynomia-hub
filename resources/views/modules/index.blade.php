@extends('layouts.app')
@section('title', $def['label'])
@section('content')
{{-- خطاف لافتة الوحدة (تنبيهات الأرشفة والتحويل) — لا أثر لوحدةٍ بلا ملف --}}
@includeIf('modules.notice.' . $module)
{{-- ترويسة هوية الوحدة: أيقونة ولون مجموعتها + العدد الحي --}}
@php
    $canAdd = \App\Support\Access\CompanyGrants::mayAdd(auth()->user(), $module);
    $look = hub_mod_look($module);
    $stHid = in_array(hub_status_col($module), \App\Support\Platform\Modules\FieldMask::columns($module), true);
@endphp
<div class="lx-head" style="--mh:{{ $look['color'] }}">
    <span class="lx-ico">{{ $look['icon'] }}</span>
    <div>
        <h2>{{ $def['label'] }}
            <span class="lx-count">{{ number_format(method_exists($rows, 'total') ? $rows->total() : count($rows)) }} سجل</span>@if ($trash) <span class="sub">— 🗑 السلة</span>@endif</h2>
    </div>
    <div class="spacer"></div>
    {{-- الإجراءات في الترويسة نفسها — نمط «رأس صفحةٍ» واحد: الهوية بدايةً والفعل نهايةً --}}
    <div class="rh-acts">
        {{-- تثبيت الوحدة في رصيف «مثبّتاتي» بالشريط — نقرةٌ من مكانها --}}
        @php $pinTok = 'm:' . $module; $isPin = hub_is_pinned($pinTok); @endphp
        <form method="POST" action="{{ route('prefs.pin') }}" class="inline">@csrf
            <input type="hidden" name="token" value="{{ $pinTok }}">
            <button class="btn ghost sm" title="{{ $isPin ? 'مثبّتة — انقر للإزالة' : 'ثبّت في الشريط الجانبي' }}">{{ $isPin ? '📌 مثبّتة' : '📌 تثبيت' }}</button>
        </form>
        {{-- «المُسنَد إليّ» — نقرةٌ إلى ما يخصّك في كلِّ وحدةٍ لها مسؤول (المهام أوّلاً) --}}
        @php $asgF = hub_has_assignee_col($module) ? collect($def['fields'] ?? [])->firstWhere('col', 'assignee_id') : null; @endphp
        @if (! $trash && $asgF)
            @php $asgOn = (string) (request('f')[$asgF['key']] ?? '') === (string) auth()->id(); @endphp
            <a class="btn {{ $asgOn ? 'p' : 'ghost' }} sm"
               href="{{ $asgOn ? route('m.index', $module) : route('m.index', ['module' => $module, 'f' => [$asgF['key'] => auth()->id()]]) }}">👤 المُسنَد إليّ</a>
        @endif
        @if (! $trash && ($def['status'] ?? null) && ! $stHid)
            <a class="btn ghost sm" href="{{ route('m.board', $module) }}">🗂 كانبان</a>
        @endif
        @if (! $trash && (hub_exporter() || hub_can(auth()->user(), $module, 'export')))
            @php $xNight = hub_export_blocked_now($module); @endphp
            {{-- الزرُّ يبقى كما هو؛ يُضاف إليه سببُ المنعِ **قبل** النقر لا بعده --}}
            <a class="btn ghost sm" href="{{ route('m.export', ['module' => $module] + request()->query()) }}"
               @if ($xNight) title="{{ 'نقل الملفات ممنوع خارج وقت العمل — يعود متاحاً مع بداية الدوام' }}" @endif>📤 CSV @if ($xNight)🌙@endif</a>
        @endif
        @if (! $trash && $canAdd && ! hub_scoped(auth()->user()))
            <a class="btn ghost sm" href="{{ route('m.import', $module) }}">📥 استيراد</a>
        @endif
        @if (! $trash && $canAdd)
            <a class="btn p sm" id="newbtn" href="{{ route('m.create', $module) }}">＋ جديد <span class="kbd">n</span></a>
        @endif
    </div>
</div>
{{-- لوحةٌ خاصة بالوحدة فوق جدولها (اختيارية) — الجدول للتحرير وهذه للقرار --}}
@includeIf('modules.catalog.' . $module)
<div class="lx-tools">
    <form class="filters" method="GET"
          hx-boost="true" hx-target="#tblzone" hx-select="#tblzone" hx-swap="outerHTML" hx-push-url="true">
        <div class="lx-search">
            <input class="inp" type="search" name="q" value="{{ hub_str(request('q')) }}" placeholder="بحث حي في {{ $def['label'] }}…"
                   hx-get="{{ route('m.index', $module) }}" hx-include="closest form"
                   hx-trigger="input changed delay:400ms" hx-target="#tblzone" hx-select="#tblzone" hx-swap="outerHTML" hx-push-url="true">
        </div>
        @if ($statusOptions)
            <select class="inp" name="status" id="fstatus" aria-label="الحالة"
                    hx-get="{{ route('m.index', $module) }}" hx-include="closest form"
                    hx-trigger="change" hx-target="#tblzone" hx-select="#tblzone" hx-swap="outerHTML" hx-push-url="true">
                <option value="">كل الحالات</option>
                @foreach ($statusOptions as $o)<option value="{{ $o }}" @selected(hub_str(request('status')) === $o)>{{ $o }}</option>@endforeach
            </select>
        @endif
        @if ($trash)<input type="hidden" name="trash" value="1">@endif
        @if (hub_str(request('month')) !== '')<input type="hidden" name="month" value="{{ hub_str(request('month')) }}">@endif
        @if (request()->boolean('org'))<input type="hidden" name="org" value="1">@endif
        {{-- المفتاح والقيمة نصّان أو لا يُبثّان: `?f[x][]=y` كان يُلقى في htmlspecialchars فتسقط الشاشة --}}
        @foreach ((array) request('f', []) as $fk => $fv)@if (is_string($fk) && is_string($fv))<input type="hidden" name="f[{{ $fk }}]" value="{{ $fv }}">@endif @endforeach
        @php
            // باني الفلاتر المتقدم: الحقول القابلة للترشيح فقط (لا أسرار/ملفات/مراجع) وغير المخفية عن المستخدم
            $advFields = collect($def['fields'])
                ->filter(fn ($f) => isset(\App\Http\Controllers\Web\ModuleController::FL_OPS[$f['type'] ?? 'text'])
                    && hub_field_mode(auth()->user(), $module, $f['key']) !== 'hide')
                ->map(fn ($f) => ['k' => $f['key'], 'l' => $f['label'], 't' => $f['type'], 'o' => array_values($f['options'] ?? [])])
                ->values();
            $nfl = count((array) request('fl', []));
        @endphp
        @if ($advFields->isNotEmpty() && ! $trash)
            <details class="ddwrap advfl" @if ($nfl) open @endif>
                <summary class="btn ghost sm ddsum">⚙ فلاتر@if ($nfl) <span class="bdg">{{ $nfl }}</span>@endif ▾</summary>
                <div class="card ddpanel advbox" data-advfl
                     data-fields='@json($advFields)'
                     data-ops='@json(\App\Http\Controllers\Web\ModuleController::FL_OPS)'
                     data-lbl='@json(\App\Http\Controllers\Web\ModuleController::FL_LABELS)'
                     data-init='@json(array_values((array) request('fl', [])))'>
                    <div class="advrows"></div>
                    <div class="advacts">
                        <button class="btn ghost xs" type="button" data-advadd>＋ شرط</button>
                        <span class="spacer"></span>
                        <button class="btn xs" type="submit">تطبيق</button>
                    </div>
                </div>
            </details>
        @endif
        <noscript><button class="btn sm" type="submit">بحث</button></noscript>
    </form>
    <div class="spacer"></div>
    {{-- العروض والأعمدة خارج منطقة التبديل الحي (#tblzone): نماذج عادية غير مُعزَّزة
         كي لا يبتلع htmx تأكيد الحذف أو رد الحد ٤٢٢، ولا يمسحها البحث الحي --}}
    @if ($faceName)
        {{-- شكلُ العرض: خارج منطقة التبديل الحيّ كي يُحفظ بنموذجٍ عاديّ --}}
        <form method="POST" action="{{ route('prefs.shape') }}" class="fx-pick" role="group" aria-label="شكل العرض">@csrf<input type="hidden" name="module" value="{{ $module }}">
            <button name="shape" value="face" class="{{ $face ? 'on' : '' }}" aria-pressed="{{ $face ? 'true' : 'false' }}">{{ $faceName }}</button><button name="shape" value="table" class="{{ $face ? '' : 'on' }}" aria-pressed="{{ $face ? 'false' : 'true' }}">جدول</button>
        </form>
    @endif
    <div class="lx-seg">
    <details class="ddwrap">
        <summary class="btn ghost sm ddsum">📑 {{ $activeView?->name ?? 'العروض' }} ▾</summary>
        <div class="card ddpanel">
            @forelse ($views as $v)
                <div style="display:flex;gap:6px;align-items:center;padding:4px 0">
                    <a href="{{ $v->url() }}" style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">{{ $v->is_default ? '⭐ ' : '' }}{{ $v->name }}</a>
                    <form method="POST" action="{{ route('views.default', $v->id) }}" class="inline">@csrf
                        <button class="btn ghost xs" title="{{ $v->is_default ? 'إلغاء الافتراضي' : 'اجعله الافتراضي — يُفتح تلقائياً' }}">{{ $v->is_default ? '★' : '☆' }}</button></form>
                    <form method="POST" action="{{ route('views.destroy', $v->id) }}" class="inline" data-confirm="حذف هذا العرض؟">
                        @csrf @method('DELETE')<button class="btn ghost xs" aria-label="حذف العرض {{ $v->name }}">✕</button></form>
                </div>
            @empty
                <div class="sub" style="padding:4px 0">لا عروض محفوظة — رشّح وابحث وافرز ثم احفظ النتيجة باسم</div>
            @endforelse
            {{-- حقل الاستعلام يُملأ من العنوان لحظة الإرسال ليواكب البحث الحي المدفوع للعنوان --}}
            <form method="POST" action="{{ route('views.store') }}" data-save-query
                  style="display:flex;gap:6px;align-items:center;margin-top:8px;border-top:1px solid var(--brd);padding-top:8px;flex-wrap:wrap">
                @csrf
                <input type="hidden" name="module" value="{{ $module }}">
                <input type="hidden" name="query" value="{{ request()->getQueryString() }}">
                <label class="vh" for="sv-name">اسم العرض</label>
                <input class="inp" id="sv-name" name="name" maxlength="60" required placeholder="اسم العرض الحالي…" style="flex:1;min-width:130px">
                <label class="chk sub"><input type="checkbox" name="default" value="1"> افتراضي</label>
                <button class="btn sm">💾 حفظ</button>
            </form>
        </div>
    </details>
    <details class="ddwrap">
        <summary class="btn ghost sm ddsum">⚙️ الأعمدة ▾</summary>
        <div class="card ddpanel" style="max-height:320px;overflow:auto">
            @php $curCols = collect($columns)->pluck('key')->all(); @endphp
            <form method="POST" action="{{ route('prefs.cols') }}">
                @csrf
                <input type="hidden" name="module" value="{{ $module }}">
                @foreach ($allFields as $af)
                    <label class="chk" style="display:flex;padding:2px 0"><input type="checkbox" name="cols[]" value="{{ $af['key'] }}" @checked(in_array($af['key'], $curCols, true))> {{ $af['label'] }}</label>
                @endforeach
                <div style="display:flex;gap:6px;margin-top:8px">
                    <button class="btn sm">حفظ أعمدتي</button>
                    <button class="btn ghost sm" name="reset" value="1">↺ الافتراضي</button>
                </div>
            </form>
        </div>
    </details>
    </div>
    @if (hub_can(auth()->user(), $module, 'd'))
        <a class="btn ghost sm" href="{{ route('m.index', [$module, 'trash' => $trash ? null : 1]) }}">{{ $trash ? '↩ عودة للسجلات' : '🗑 السلة' }}</a>
    @endif
</div>
<div id="tblzone" hx-boost="true" hx-target="#tblzone" hx-select="#tblzone" hx-swap="outerHTML"
     hx-push-url="true" hx-select-oob="#flash:innerHTML,#fstatus">
    @if ($apMap && count($apMap['items']) > 1)@include('partials.approval_map')
    @elseif ($stations && ! $face)@include('lds.stations', ['say' => 'اضغط محطةً لتصفية القائمة'])@endif
    @if ($filters)<div class="toolbar">
        @foreach ($filters as $fl)
            {{-- إزالة الفلتر تُسقط معه علامة العرض: العرض المطبَّق لم يعد قائماً --}}
            <span class="chip">{{ $fl['label'] }} {{ $fl['op'] ?? ':' }} {{ $fl['name'] }}<a href="{{ $fl['rmurl'] ?? request()->fullUrlWithQuery(['f' => null, 'page' => null, 'view' => null]) }}" title="إزالة">✕</a></span>
        @endforeach
    </div>@endif
    @php
        // الإجراءات الجماعية: تظهر أعمدة التحديد لمن يملك فعلاً جماعياً واحداً على الأقل
        // الحرّاس هنا نسخةٌ من حرّاس الخادم: زرٌّ يُعرض ثم يُردّ بـ٤٠٣ عيبُ واجهةٍ لا أمان
        $bulkStatus = ! $trash && ! empty($def['status']) && hub_can(auth()->user(), $module, 'e')
            && hub_field_mode(auth()->user(), $module, (string) (hub_status_field($module)['key'] ?? 'status')) === ''
            && ! hub_needs_approval(auth()->user(), $module, 'e');
        $bulkDelete = ! $trash && hub_can(auth()->user(), $module, 'd')
            && ! hub_needs_approval(auth()->user(), $module, 'd');
        $bulkExport = ! $trash && (hub_exporter() || hub_can(auth()->user(), $module, 'export'));
        $canBulk = $bulkStatus || $bulkDelete || $bulkExport;
        $statusOpts = $bulkStatus ? (hub_status_field($module)['options'] ?? []) : [];
        $bulkStatus = $bulkStatus && count($statusOpts) > 0;
        $mayOn = \App\Support\Access\CompanyAuthority::among($module, $rows->items());     // وأدواتُ الصفّ بشركته
    @endphp
    @if ($face && count($rows))
        <div class="fx-bar">
            @if ($canBulk)<label class="chk"><input type="checkbox" id="ballsel"> تحديد الكل</label>@endif
            @if ($stations)<ol class="fx-line" aria-label="{{ hub_status_field($module)['label'] ?? 'الحالة' }}">@foreach ($stations as $s)<li class="{{ 'h-' . $s['hue'] }} {{ $s['on'] ? 'on' : '' }} {{ $s['n'] ? '' : 'nil' }}"><a href="{{ $s['url'] }}" @if ($s['on']) aria-current="true" @endif>{{ $s['name'] }}<b>{{ $s['n'] }}</b></a></li>@endforeach</ol>@else<span class="spacer"></span>@endif
            <details class="ddwrap"><summary class="btn ghost sm ddsum">{{ $sortKey ? 'الترتيب: ' . (collect($columns)->firstWhere('key', $sortKey)['label'] ?? 'مخصّص') . ($sortDir === 'asc' ? ' ▲' : ' ▼') : 'الأحدث أولاً' }} ▾</summary>
                <div class="card ddpanel fx-sort">@foreach ($columns as $f)@php $ns = ($sortKey === $f['key'] && $sortDir === 'desc') ? 'asc' : 'desc'; @endphp<a class="{{ $sortKey === $f['key'] ? 'on' : '' }}" href="{{ request()->fullUrlWithQuery(['s' => $f['key'], 'd' => $ns, 'page' => null]) }}">{{ $f['label'] }}@if ($sortKey === $f['key']) {{ $sortDir === 'asc' ? '▲' : '▼' }}@endif</a>@endforeach</div></details>
        </div>
        @php [$xs] = \App\Support\Platform\Modules\Face::rows($module, $def, $rows->items(), $columns); $F = \App\Support\Platform\Modules\Face::class; @endphp
        <div class="face" data-face="{{ $face }}">@include('modules.faces.' . $face)</div>
    @else
    <div class="card pad0 lx-list">
        <div class="tblwrap">
        <table class="tbl">
            <thead><tr>
                @if ($canBulk)<th class="bsel"><input type="checkbox" id="ballsel" aria-label="تحديد الكل"></th>@endif
                @foreach ($columns as $f)
                    @php $ns = ($sortKey === $f['key'] && $sortDir === 'desc') ? 'asc' : 'desc'; @endphp
                    <th><a href="{{ request()->fullUrlWithQuery(['s' => $f['key'], 'd' => $ns, 'page' => null]) }}">{{ $f['label'] }}@if ($sortKey === $f['key']) {{ $sortDir === 'asc' ? '▲' : '▼' }}@endif</a></th>
                @endforeach
                <th class="acts">إجراءات</th>
            </tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr>
                    @if ($canBulk)<td class="bsel"><input type="checkbox" class="brow" value="{{ $row->id }}" aria-label="تحديد السجل"></td>@endif
                    @foreach ($columns as $f)
                        <td>
                            @if ($f['key'] === ($def['display'] ?? null))
                                {{-- (الجولة 1 · F36) اسمُ السجل رابطٌ لصفحته — لا صيدَ لأيقونة 👁 الصغيرة وحدها --}}
                                <a class="lx-link" hx-boost="false" href="{{ route('m.show', [$module, $row->id]) }}">@include('partials._display', ['f' => $f, 'row' => $row, 'labels' => $labels, 'ctx' => 'table'])</a>
                            @else
                                @include('partials._display', ['f' => $f, 'row' => $row, 'labels' => $labels, 'ctx' => 'table'])
                            @endif
                            @if (isset($ruled[$row->id]) && $f['key'] === 'status')<span class="bdg {{ $ruled[$row->id]['tone'] }}" title="{{ $ruled[$row->id]['why'] }}">{{ $ruled[$row->id]['label'] }}</span>@endif
                            @if ($module === 'fin' && $f['key'] === 'state')
                                {{-- (الجولة 1 · F18) «متأخرة فعلاً» تُحسب من الاستحقاق والمدفوع لا من الحالة
                                     المكتوبة — فحالة «متأخرة» لا يكتبها أحدٌ آلياً ويخفيها فلترُ الحالة --}}
                                @php $odDays = \App\Support\Platform\Modules\FieldMask::hidden('fin', ['due', 'state', 'total', 'paid']) ? null : \App\Models\FinDocument::overdueDays($row); @endphp
                                @if ($odDays !== null)<span class="bdg bad" title="تجاوز تاريخ الاستحقاق ولم يُسدَّد">⏰ متأخرة فعلاً ({{ $odDays }} يوماً)</span>@endif
                            @endif
                        </td>
                    @endforeach
                    <td class="acts lx-acts">
                        <a class="lx-ib" hx-boost="false" href="{{ route('m.show', [$module, $row->id]) }}" title="عرض" aria-label="عرض السجل">👁</a>
                        @if ($trash)
                            {{-- خارج تعزيز htmx: الاستعادة داخل #tblzone كانت تُبدَّل جزئياً فتترك
                                 ترويسةً ملتبسة («1 سجل — السلة» فوق الجدول الكامل) بلا رسالة نجاح --}}
                            <form method="POST" action="{{ route('m.restore', [$module, $row->id]) }}" class="inline" hx-boost="false">@csrf<button class="lx-ib" type="submit" title="استعادة" aria-label="استعادة السجل">↩</button></form>
                        @else
                            @php $shut = \App\Support\Platform\Modules\RecordDesk::settled($module, $row); @endphp
                            @if (! $shut && $mayOn('e', $row))<a class="lx-ib" hx-boost="false" href="{{ route('m.edit', [$module, $row->id]) }}" title="تعديل" aria-label="تعديل السجل">✎</a>@endif
                            @if (! $shut && $mayOn('d', $row))
                                {{-- hx-boost="false" إلزاميّة هنا (الجولة 1 · F8): داخل #tblzone المعزَّز كان
                                     htmx يعترض الإرسال بمستمعٍ على النموذج نفسه ويطلق الحذف غيرَ عابئٍ
                                     بـpreventDefault الذي يوقفه مسلِّحُ data-confirm — فحُذف السجل بنقرةٍ
                                     واحدة بلا تأكيد (أثبتها وكيل المحاكاة 1 ثلاث مرات) --}}
                                <form method="POST" action="{{ route('m.destroy', [$module, $row->id]) }}" class="inline" hx-boost="false" data-confirm="نقل السجل إلى السلة؟">@csrf @method('DELETE')<button class="lx-ib dn" type="submit" title="حذف" aria-label="حذف السجل">🗑</button></form>
                            @endif
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="{{ count($columns) + 1 + ($canBulk ? 1 : 0) }}" class="empty">
                    <span class="big">{{ $trash ? '🗑' : '📄' }}</span>
                    {{ $trash ? 'السلة فارغة' : (hub_str(request('q')) !== '' ? 'لا نتائج للبحث' : 'لا سجلات بعد') }}
                    @if (! $trash && hub_str(request('q')) === '' && $canAdd)<div style="margin-top:10px"><a class="btn p sm" hx-boost="false" href="{{ route('m.create', $module) }}">أضف أول سجل</a></div>@endif
                </td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
    </div>
    @endif
    {{ $rows->links('partials.pagination') }}
    @if ($canBulk)
        {{-- شريط الإجراءات الجماعية: يطفو حين يُحدد سجل — الحذف بضغطتي تأكيد --}}
        <form id="bulkbar" method="POST" action="{{ route('m.bulk', $module) }}" hidden aria-live="polite">
            @csrf
            <b><span id="bulkn">0</span> محدد</b>
            @if ($bulkStatus)
                <label class="bulkgrp">
                    <select name="status" class="inp" aria-label="الحالة الجديدة">
                        @foreach ($statusOpts as $o)<option value="{{ $o }}">{{ $o }}</option>@endforeach
                    </select>
                    <button class="btn sm" type="submit" name="do" value="status">تغيير الحالة</button>
                </label>
            @endif
            @if ($bulkExport)
                {{-- إنذارُ الليل (N-8): `m.bulk` محظورٌ خارجَ الدوامِ كنظيرِه المفرد،
                     وكان الزرُّ وحدَه بلا وسمٍ — فيُضغط ويُردّ ٤٠٣ بلا سابقِ إنذار. --}}
                <button class="btn ghost sm" type="submit" name="do" value="export"
                    @if ($xNight) title="التصديرُ محظورٌ خارجَ ساعاتِ الدوام — يتطلّب مفتاح «تصدير خارج الدوام»" @endif
                >⬇ تصدير المحدد @if ($xNight)🌙@endif</button>
            @endif
            @if ($bulkDelete)
                <button class="btn ghost sm dn" type="submit" name="do" value="delete"
                        data-confirm="نقل السجلات المحددة إلى السلة؟">🗑 حذف</button>
            @endif
            <button class="btn ghost sm" type="button" id="bulkclear">إلغاء</button>
        </form>
    @endif
</div>
@endsection
