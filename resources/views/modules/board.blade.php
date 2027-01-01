@extends('layouts.app')
@section('title', 'كانبان — ' . $def['label'])
@section('content')
@php
    $canAdd = \App\Support\Access\CompanyGrants::mayAdd(auth()->user(), $module);
    $today = now()->toDateString();
    // مفتاح حقل الحالة (قد يخالف اسم العمود) — به تُبنى رابط التعبئة المسبقة لزر ＋
    $statusKey = collect($def['fields'] ?? [])->firstWhere('col', $statusCol)['key'] ?? $statusCol;
    /*
     * **لا وعدَ بسحبٍ لا يقع** (الجولة 2 · G17): حقلُ الحالة في وحداتٍ كالأصول
     * **مقفولٌ عمداً** — يُكتب عبر سكّتِه المدقَّقة وحدَها (خريطةُ الانتقالات وسجلُّ
     * الحركة)، فكان الشريطُ يَعِد «اسحب لتغيير حالتها فوراً» ثم يُردّ الجميعُ حتى
     * المالك (رصدها وكيلُ محاكاةِ الحادثة). الآن: الوعدُ يُقال لمن يقع له، ومن
     * حقلُه مقفولٌ يُدَلّ على مساره الحقيقيّ بدل أن يُجرَّب ويُحبَط.
     */
    $statusLocked = (bool) (collect($def['fields'] ?? [])->firstWhere('col', $statusCol)['locked'] ?? false);
    // من يعدّل في شركةٍ دون أخرى يسحب بطاقاتِها وحدَها
    $mayOn = \App\Support\Access\CompanyAuthority::among($module, collect($cols)->flatten(1));
    $someCo = \App\Support\Access\CompanyAuthority::companies(auth()->user(), $module, 'e') !== [];
@endphp
@php $look = hub_mod_look($module); @endphp
@component('partials.pagehead', ['icon' => $look['icon'] ?? '🗂', 'title' => 'كانبان — ' . $def['label'],
    'crumb' => $def['label'], 'crumbUrl' => route('m.index', $module),
    'sub' => $statusLocked
        ? 'لوحةُ متابعةٍ للعرض — حالةُ ' . $def['label'] . ' تُغيَّر من صفحة السجلّ عبر مسارها المدقَّق (يحفظ «من ← إلى» وسببَه)، لا بالسحب'
        : (hub_can(auth()->user(), $module, 'e')
            ? 'اسحب أي بطاقة إلى عمود آخر لتغيير حالتها فوراً'
            : ($someCo ? 'تُنقل بطاقاتُ الشركات التي لك فيها التعديل، وبطاقاتُك المسندةُ إليك'
                : 'لوحةُ عرض — نقلُ البطاقات يحتاج صلاحيّةَ تعديل (وبطاقاتُك المسندةُ إليك تُنقل)')),
    'back' => route('m.index', $module), 'backLabel' => 'عرض القائمة'])
    @if ($canAdd)
        <a class="btn p sm" href="{{ route('m.create', $module) }}">＋ جديد</a>
    @endif
@endcomponent
@php $kTot = collect($cols)->sum(fn ($i) => count($i)); @endphp
@if ($kTot)
<div class="pe-flow" role="img" aria-label="{{ collect($cols)->map(fn ($i, $s) => $s . ' ' . count($i))->implode('، ') }}">
    @foreach ($cols as $status => $items)@if (count($items))<span class="{{ 'h-' . \App\Support\Platform\Modules\StatusHue::of($status) }}" style="--n:{{ count($items) }}"><b>{{ count($items) }}</b> {{ $status }}</span>@endif
    @endforeach
</div>
@endif
<div class="kanban" data-kanban data-url="{{ route('m.status', [$module, '__ID__']) }}"
     data-can="{{ ! $statusLocked && hub_can(auth()->user(), $module, 'e') ? 1 : 0 }}"
     data-locked="{{ $statusLocked ? 1 : 0 }}">
    @foreach ($cols as $status => $items)
        @php
            // مسار المبيعات رقماً لا عدّاد بطاقات: مجموع القيم والقيمة المرجّحة
            // باحتمال الإغلاق — حقلان مخزَّنان كانا يُملآن ولا يُجمعان في أي مكان
            // وعملتان لا تُجمعان: عمودٌ مختلطُ العملات تُكتب كلُّ عملةٍ فيه وحدَها
            $kBy = \App\Support\Platform\Modules\FieldMask::hidden($module, ['value', 'currency']) ? collect()
                : collect($items)->filter(fn ($r) => (float) ($r->value ?? 0) > 0)->groupBy(fn ($r) => \App\Support\Finance\Currency::canon($r->currency ?? null));
            $kSum = fn ($rs) => $rs->sum(fn ($r) => (float) $r->value);
            $kWeighted = fn ($rs) => $rs->sum(fn ($r) => (float) $r->value * ((float) ($r->prob ?? 0) / 100));
        @endphp
        <div class="kcol {{ 'h-' . \App\Support\Platform\Modules\StatusHue::of($status) }}" data-status="{{ $status }}">
            <div class="khead">
                <span class="bdg {{ hub_tone($status) }}">{{ $status }}</span>
                <span class="kcount sub">{{ count($items) }}</span>
                @foreach ($kBy as $kCur => $rs)
                    <span class="sub mono" style="flex-basis:100%;margin-top:2px"
                          title="مجموع القيم{{ $kWeighted($rs) > 0 ? ' · المرجّح باحتمال الإغلاق' : '' }}">
                        {{ number_format($kSum($rs), 0) }}{{ $kBy->count() > 1 ? ' ' . $kCur : '' }}@if ($kWeighted($rs) > 0 && round($kWeighted($rs)) != round($kSum($rs))) · مرجّح {{ number_format($kWeighted($rs), 0) }}@endif
                    </span>
                @endforeach
                @if ($canAdd)
                    <a class="kadd" href="{{ route('m.create', $module) }}?{{ http_build_query([$statusKey => $status]) }}"
                       title="إضافة في «{{ $status }}»" aria-label="إضافة سجل في حالة {{ $status }}">＋</a>
                @endif
            </div>
            <div class="kbody">
                @forelse ($items as $row)
                    @php
                        $due = $dueF ? $row->{$dueF['col']} : null;
                        $due = $due ? substr((string) $due, 0, 10) : null;
                        $overdue = $due && $due < $today && ! hub_is_closed($row->{$statusCol} ?? null);
                        $prio = $prioF ? $row->{$prioF['col']} : null;
                        $who = $assigneeF ? ($assigneeNames[$row->{$assigneeF['col']}] ?? null) : null;
                        $bot = $digital[$row->assignee_deployment_id ?? ''] ?? null;
                        $ref = $refF ? ($refNames[$row->{$refF['col']}] ?? null) : null;
                    @endphp
                    {{-- data-mine: بطاقةُ المسنَد إليه تُسحب ولو بلا صلاحيّة تعديلٍ عامّة —
                         الخادمُ يحسم (الجولة 1 · F27)، والواجهةُ لا تُطفئ سحبَه صامتةً --}}
                    <div class="kcard" draggable="true" data-id="{{ $row->id }}"
                         data-mine="{{ ($assigneeF && (string) $row->{$assigneeF['col']} === (string) auth()->id()) || $mayOn('e', $row) ? 1 : 0 }}">
                        <a href="{{ route('m.show', [$module, $row->id]) }}">{{ \Illuminate\Support\Str::limit(\App\Support\Platform\Modules\FieldMask::title($module, $row) ?: $row->id, 60) }}</a>
                        @if ($ref)<div class="kref sub">{{ \Illuminate\Support\Str::limit($ref, 34) }}</div>@endif
                        @if ($prio || $due || $who || $bot)
                            <div class="kmeta">
                                @if ($prio)<span class="bdg {{ hub_tone($prio) }}">{{ $prio }}</span>@endif
                                @if ($due)<span class="kdue mono {{ $overdue ? 'late' : '' }}" title="{{ $overdue ? 'متأخرة عن الاستحقاق: ' . $due : 'الاستحقاق: ' . $due }}">{{ $overdue ? '⚠' : '📅' }} {{ $due }}</span>@endif
                                @if ($who)<span class="kwho" title="المسؤول: {{ $who }}"><span class="kav">{{ mb_substr($who, 0, 1) }}</span>{{ \Illuminate\Support\Str::limit($who, 16) }}</span>
                                @elseif ($bot)<span class="kwho" title="بيد {{ $bot }} (موظف رقمي)"><span class="kav" aria-hidden="true">🤖</span>{{ \Illuminate\Support\Str::limit($bot, 16) }}، موظف رقمي</span>@endif
                            </div>
                        @endif
                    </div>
                @empty
                    <div class="kempty sub">لا بطاقات — اسحب بطاقةً هنا{{ $canAdd ? ' أو أضف بزر ＋' : '' }}</div>
                @endforelse
            </div>
        </div>
    @endforeach
</div>
@endsection
