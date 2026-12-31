@extends('layouts.app')
@section('title', $role ? 'تعديل دور' : 'دور جديد')
@section('content')
@include('partials.pagehead', ['icon' => '🎭', 'title' => $role ? 'تعديل دور: ' . $role->name : 'دور جديد',
    'crumb' => 'الأدوار والصلاحيات', 'crumbUrl' => route('roles.index'), 'back' => route('roles.index'), 'backLabel' => 'الأدوار',
    'sub' => 'ابدأ من قالبٍ أو من دورٍ قائم، ثم اضبط ما تحتاجه وحده — لا حاجة للمرور على كل وحدة'])

@php
    // **ما بنيتَه يبقى بعد خطأ التحقّق**: الصفحة كانت تُعاد من قاعدة البيانات
    // لا من `old()`، فاسمٌ فارغ يمحو مئة نقرةٍ على المصفوفة والرايات والقيود.
    $mx = $role ? (is_array($role->matrix) ? $role->matrix : (json_decode($role->matrix ?? '[]', true) ?: [])) : [];
    $rfFlags = $role ? (is_array($role->flags) ? $role->flags : (json_decode($role->flags ?? '[]', true) ?: [])) : [];
    $fr = $role ? (is_array($role->field_rules) ? $role->field_rules : (json_decode($role->field_rules ?? '[]', true) ?: [])) : [];
    if ($role) $rfFlags += [\App\Support\Access\OneCompany::FLAG => 1];   // دورٌ كُتب قبل الراية يجمع كما كان
    if (old('matrix_submitted')) $mx = (array) old('matrix', []);
    if (old('flags_submitted')) $rfFlags = (array) old('flags', []);
    if (old('fr_submitted')) {
        $fr = collect((array) old('fr', []))->map(fn ($f) => array_filter((array) $f,
            fn ($m) => in_array($m, ['ro', 'hide'], true)))->filter()->all();
    }
    $risky = \App\Http\Controllers\Web\RoleController::RISKY_FLAGS;
    $modCount = collect($groups)->sum(fn ($g) => count($g['items']));
@endphp

@php
    $opHue = ['v' => 'sky', 'a' => 'teal', 'e' => 'amber', 'd' => 'coral'];
    $flags = \App\Http\Controllers\Web\RoleController::FLAGS;
    $scopeNow = old('scope', $role?->scope ?? 'proj');
    $frCount = collect($fr)->sum(fn ($f) => count(array_filter((array) $f)));
    // الاسمُ قبل الشرطة والشرحُ بعدها — كما كُتبت الرايةُ في مصدرها
    $cut = fn (string $l) => array_pad(array_map('trim', preg_split('/\s+—\s+|\s*\((?=.*\)$)/u', rtrim($l, ')'), 2)), 2, '');
@endphp

<form method="POST" action="{{ $role ? route('roles.update', $role) : route('roles.store') }}" id="roleform" class="ra">
    @csrf @if($role)@method('PUT')@endif

    {{-- بطاقةُ المفتاح: ما يفتحه هذا الدور الآن، تتبدّل مع كل ضغطة --}}
    <aside class="ra-key lead" aria-label="ما يبلغه الدور">
        <div class="ra-id">
            <label for="rf-name">اسم الدور <b class="req">*</b></label>
            <input class="inp" id="rf-name" name="name" value="{{ old('name', $role?->name) }}" required maxlength="80" placeholder="مثال: محاسب الفروع">
        </div>
        <fieldset class="ra-scope"><legend>النطاق</legend>
            <label><input type="radio" name="scope" value="all" @checked($scopeNow === 'all')><span><b>كل النظام</b></span></label>
            <label><input type="radio" name="scope" value="proj" @checked($scopeNow === 'proj')><span><b>حسب المشروع</b><small>يرى مشاريعه وسجلاتها فقط</small></span></label>
        </fieldset>
        <dl class="ra-sum" aria-live="polite">
            @foreach ($ops as $op => $lbl)
                <div class="{{ 'h-' . $opHue[$op] }}" data-sum="{{ $op }}"><dt>{{ $lbl }}</dt><dd><b>0</b><small>من {{ $modCount }}</small></dd><i aria-hidden="true"></i></div>
            @endforeach
        </dl>
        <ul class="ra-map" aria-hidden="true">
            @foreach ($groups as $gLabel => $g)
                <li><span>{{ $gLabel }}</span><em>@foreach ($g['items'] as $mk => $md)<i data-at="{{ $mk }}" title="{{ $md['label'] }}"></i>@endforeach</em></li>
            @endforeach
        </ul>
        <p class="ra-hot"><b data-hot>0</b> صلاحية حسّاسة <span data-fr>{{ $frCount }}</span> قيد حقل</p>
        <div class="formfoot"><button class="btn p">حفظ الدور</button><a class="btn ghost" href="{{ route('roles.index') }}">إلغاء</a></div>
    </aside>

    <div class="ra-main">
        @unless ($role)
            {{-- قالبٌ جاهز: بدايةٌ لا قيد — يملأ الشبكة ثم تُعدَّل بحرية --}}
            <section class="ra-tpl">
                <h3>قالب جاهز <small>يسري عند الحفظ إن تركت المصفوفة فارغة، وما تؤشّره بيدك يعلو عليه</small></h3>
                <div>
                    <label><input type="radio" name="template" value="" @checked(! old('template'))><span><b>من الصفر</b><small>لا شيء محدَّد، اضبط المصفوفة بنفسك.</small></span></label>
                    @foreach ($templates as $tk => $t)
                        <label><input type="radio" name="template" value="{{ $tk }}" @checked(old('template') === $tk)><span><b>{{ $t['label'] }}</b><small>{{ $t['why'] }}</small></span></label>
                    @endforeach
                </div>
                @if (count($others))<p>أو ابدأ من دورٍ قائم: <a href="{{ route('roles.index') }}">استنسخه من قائمة الأدوار</a> ثم عدّل النسخة.</p>@endif
            </section>
        @endunless

        {{-- المصفوفة: كلُّ وحدةٍ خطٌّ عليه أربعُ محطات --}}
        <section class="ra-mx" id="ra-mx">
            <header>
                <h3>مصفوفة الصلاحيات <small>{{ $modCount }} وحدة في {{ count($groups) }} مجموعات</small></h3>
                <span class="ra-count" id="mxcount">—</span>
            </header>
            <div class="ra-bar">
                <input class="inp" id="mxq" type="search" placeholder="ابحث في الوحدات" aria-label="ابحث في الوحدات" autocomplete="off">
                <button type="button" class="ra-tog" id="mxonly" aria-pressed="false">الممنوح فقط</button>
                <button type="button" class="ra-tog" id="mxopen" data-open="0">افتح الكل</button>
                <span class="ra-cols"><small>أضِف لكل المعروض</small>@foreach ($ops as $op => $lbl)<button type="button" class="{{ 'h-' . $opHue[$op] }}" data-col="{{ $op }}" aria-label="كل «{{ $lbl }}»">{{ $lbl }}</button>@endforeach<button type="button" data-col="none">امسح الكل</button></span>
            </div>
            <p class="ra-note">الإضافة أو التعديل أو الحذف يفعّل العرض معه: دورٌ يكتب ولا يرى لا يعمل.</p>

            @foreach ($groups as $gLabel => $g)
                @php $gSet = collect($g['items'])->filter(fn ($m, $k) => ! empty($mx[$k]))->count(); @endphp
                <details class="mxgrp ra-g" data-g="{{ $gLabel }}" {{ $gSet ? 'open' : '' }}>
                    <summary><i aria-hidden="true">{{ $g['icon'] }}</i><b>{{ $gLabel }}</b>
                        <span class="ra-strip" aria-hidden="true">@foreach ($g['items'] as $mk => $md)<i data-at="{{ $mk }}"></i>@endforeach</span>
                        <span class="ra-gc"><b data-gcount="{{ $gLabel }}">{{ $gSet }}</b> من {{ count($g['items']) }}</span>
                    </summary>
                    {{-- **اسمٌ يقول الحقيقة**: هذه الأزرار **تُسند** لا تُضيف، ويسبق السحبَ تأكيدٌ يعدّ ما يُزال. --}}
                    <div class="ra-set"><span>اضبط الكلَّ على:</span>
                        <button type="button" data-grp="{{ $gLabel }}" data-set="v">عرضٌ فقط</button>
                        <button type="button" data-grp="{{ $gLabel }}" data-set="vae">عرض + إضافة + تعديل</button>
                        <button type="button" data-grp="{{ $gLabel }}" data-set="vaed">كلُّ شيء</button>
                        <button type="button" data-grp="{{ $gLabel }}" data-set="">لا شيء</button>
                    </div>
                    <table class="ra-t matrix">
                        <thead><tr><th scope="col">الوحدة</th>@foreach ($ops as $op => $l)<th scope="col"><button type="button" data-gcol="{{ $op }}" title="بدّل «{{ $l }}» لهذه المجموعة">{{ $l }}</button></th>@endforeach</tr></thead>
                        <tbody>
                        @foreach ($g['items'] as $mk => $md)
                            @php
                                $fineForMod = hub_fine_perms_for($mk);
                                // البحثُ يبلغ الصلاحيّاتِ الدقيقة: من يبحث «تصدير» يجد الوحداتِ التي فيها صلاحيّةُ تصدير
                                $fineQ = collect($fineForMod)->map(fn ($d, $fk) => ($d['label'] ?? '') . ' ' . $fk)->implode(' ');
                                $modQ  = mb_strtolower(trim($md['label'] . ' ' . $mk . ' ' . $fineQ));
                                // ما ضُبط منها فعلاً — يُفتح صفُّها وحدَه، فالمضبوطُ لا يُخفى
                                $fineSet = collect($fineForMod)->filter(fn ($d, $fk) => ! empty($mx[$mk][$fk]))->count();
                            @endphp
                            <tr class="mxrow" data-q="{{ $modQ }}" data-mod="{{ $mk }}">
                                <th scope="row"><b>{{ $md['label'] }}</b>@if ($need = $md['also'] ?? null) <small class="sub">ومعها «{{ hub_fine_perms()[$need[1]]['label'] }}» في {{ hub_mod($need[0])['label'] }}، وإلا بقيت مغلقة.</small>@endif
                                    <span><button type="button" data-row-toggle aria-label="تبديل كل صلاحيات {{ $md['label'] }}">الكل</button>
                                    @if ($fineForMod)<button type="button" data-fine="{{ $mk }}" aria-expanded="{{ $fineSet ? 'true' : 'false' }}" aria-label="صلاحيات دقيقة لـ{{ $md['label'] }}">دقيقة <em data-fc>{{ $fineSet }}</em>/{{ count($fineForMod) }}</button>@endif</span>
                                </th>
                                @foreach ($ops as $op => $l)
                                    <td class="{{ 'h-' . $opHue[$op] }}"><label><input type="checkbox" class="mxbox" data-op="{{ $op }}"
                                        name="matrix[{{ $mk }}][{{ $op }}]" value="1"
                                        aria-label="{{ $l }} — {{ $md['label'] }}" @checked(!empty($mx[$mk][$op]))></label></td>
                                @endforeach
                            </tr>
                            {{-- صلاحياتٌ دقيقةٌ (Permissions 360 · م1): تصريحاتٌ فوق (v/a/e/d)، منفصلةٌ عن «الكل»
                                 فهي منحٌ مقصودٌ لا يُكنَس ضمناً. ومطويّةٌ افتراضاً، والمضبوطُ منها مفتوح. --}}
                            @if ($fineForMod)
                                <tr class="mxrow finerow" data-for="{{ $mk }}" data-open="{{ $fineSet ? 1 : 0 }}"
                                    data-q="{{ $modQ }}" data-qf="{{ mb_strtolower($fineQ) }}"
                                    @style(['display:none' => ! $fineSet])>
                                    <td colspan="{{ count($ops) + 1 }}"><div class="ra-fine">
                                        @foreach ($fineForMod as $fk => $fdef)
                                            <label class="{{ ! empty($fdef['risky']) ? 'hot' : '' }}" title="{{ $fdef['hint'] ?? '' }}">
                                                <input type="checkbox" name="matrix[{{ $mk }}][{{ $fk }}]" value="1" @checked(!empty($mx[$mk][$fk]))>
                                                <span>{{ $fdef['label'] }}@if (! empty($fdef['risky']))<small>حسّاسة</small>@endif</span>
                                            </label>
                                        @endforeach
                                    </div></td>
                                </tr>
                            @endif
                        @endforeach
                        </tbody>
                    </table>
                </details>
            @endforeach
            <p id="mxnone" style="display:none">لا وحدة تطابق ما طلبت. امسح البحث أو أوقف «الممنوح فقط».</p>
        </section>

        {{-- الرايات العامة: خارج الوحدات، والواسعةُ منها في صفٍّ وحدها --}}
        <section class="ra-flags">
            <h3>الصلاحيات العامة <small>خارج مصفوفة الوحدات</small></h3>
            {{-- علامةٌ صريحة: بها يُفرَّق «أُلغيت كلها» عن «لم يُرسَل القسم» --}}
            <input type="hidden" name="flags_submitted" value="1">
            @foreach ([[false, 'تفتح شاشات', 'تُضيف لوحةً أو باباً لصاحب الدور'], [true, 'وصولٌ واسع', 'تتخطّى نطاق الدور، فامنحها بقصد. «إدارة المستخدمين» تصنع حساباتٍ وتبدّل أدوارها']] as [$hot, $ft, $fw])
                <div class="{{ $hot ? 'hot' : '' }}"><h4>{{ $ft }}<small>{{ $fw }}</small></h4>
                    <ul>
                    @foreach ($flags as $fk => $flabel)
                        @continue(in_array($fk, $risky, true) !== $hot)
                        @php [$ln, $lw] = $cut($flabel); @endphp
                        <li><label for="rf-flag-{{ $fk }}">
                            <input type="checkbox" id="rf-flag-{{ $fk }}" name="flags[{{ $fk }}]" value="1"
                                   aria-label="{{ $flabel }}" @checked(! empty($rfFlags[$fk]))>
                            <span><b>{{ $ln }}</b>@if ($lw)<small>{{ $lw }}</small>@endif</span></label></li>
                    @endforeach
                    </ul>
                </div>
            @endforeach
            <details class="ra-why"><summary>نسخ السرّ وكشفه: ما الفرق؟</summary><p>«نسخ السرّ للحافظة» ليس حاجزاً دون الكشف: منفذ الجلب واحد والنصّ يصل جهاز المستخدم في الحالين، والفرق أن الشاشة لا تعرضه. امنحه بحذر الكشف نفسه.</p></details>
        </section>

        {{-- قيود الحقول: جملٌ تُقرأ «في كذا، كذا: مخفي» --}}
        <section class="ra-fr">
            <h3>صلاحيات مستوى الحقل <small>@if ($frCount)القيود المضبوطة الآن: {{ $frCount }}@elseاختياري@endif</small></h3>
            <p class="ra-note">الحقل المخفي يختفي من الجداول والصفحات والتصدير والـAPI، ولا يُكتب حتى لو حُقن في الطلب. المالك يرى كل شيء دائماً.</p>
            {{-- **لا قائمةَ لكل حقلٍ في النظام**: ١٢٢٠ منها تتجاوز سقف PHP (max_input_vars=1000) فيُقصّ الطلب
                 صمتاً. تُعرض القيود القائمة وحدها، وتُضاف الجديدة من مُنتقٍ لا يزيد الطلب إلا بما يُضبط. --}}
            <input type="hidden" name="fr_submitted" value="1">
            <div id="frlist">
                @foreach ($fr as $mk => $fields)
                    @php $md = hub_mod((string) $mk); @endphp
                    @if ($md)
                        @foreach ((array) $fields as $fk => $mode)
                            @php $fld = collect($md['fields'] ?? [])->firstWhere('key', $fk); @endphp
                            @if ($fld && in_array($mode, ['ro', 'hide'], true))
                                <div class="frrow" data-mode="{{ $mode }}">
                                    <span>{{ $md['label'] }}</span><b>{{ $fld['label'] }}</b>
                                    <select class="inp" name="fr[{{ $mk }}][{{ $fk }}]" aria-label="قيد {{ $fld['label'] }}">
                                        <option value="ro" @selected($mode === 'ro')>قراءة فقط</option>
                                        <option value="hide" @selected($mode === 'hide')>مخفي</option>
                                        <option value="">أزِل القيد</option>
                                    </select>
                                </div>
                            @endif
                        @endforeach
                    @endif
                @endforeach
            </div>
            @if (! $frCount)<p class="ra-none" id="frempty">لا قيود مضبوطة. كل الحقول عادية لهذا الدور.</p>@endif
            <div class="ra-add">
                <select class="inp" id="fr-mod" aria-label="الوحدة"><option value="">اختر وحدة…</option>
                    @foreach ($groups as $gLabel => $g)
                        <optgroup label="{{ $gLabel }}">
                            @foreach ($g['items'] as $mk => $md)<option value="{{ $mk }}">{{ $md['label'] }}</option>@endforeach
                        </optgroup>
                    @endforeach
                </select>
                <select class="inp" id="fr-field" aria-label="الحقل" disabled><option value="">الحقل…</option></select>
                <select class="inp" id="fr-mode" aria-label="القيد"><option value="ro">قراءة فقط</option><option value="hide">مخفي</option></select>
                <button type="button" class="btn sm" id="fr-add">أضِف القيد</button>
            </div>
        @php
            // كتالوج المُنتقي: بيانٌ لا مدخلات — لا يزيد حجم الطلب بحرف
            $frCatalog = [];
            foreach ($groups as $g) {
                foreach ($g['items'] as $ck => $cm) {
                    $frCatalog[$ck] = ['label' => $cm['label'], 'fields' => array_map(
                        fn ($f) => ['k' => $f['key'], 'l' => $f['label']], (array) ($cm['fields'] ?? []))];
                }
            }
        @endphp
        <script type="application/json" id="fr-catalog">@json($frCatalog)</script>
        </section>
    </div>
    <input type="hidden" name="matrix_submitted" value="1">
</form>
<script src="{{ asset('js/pages-access.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
