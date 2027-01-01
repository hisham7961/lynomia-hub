@extends('layouts.app')
@section('title', 'سجل التدقيق')
@section('content')
@include('partials.pagehead', ['icon' => '🧾', 'title' => 'سجل التدقيق', 'crumb' => 'النظام',
    'sub' => 'من فعل ماذا، بأي سجل، من أي عنوان — ومختومٌ ببصمةٍ متشابكة تكشف أي عبثٍ مباشر بالقاعدة'])

<div class="au-seal">
    {{-- ثلاثُ حالاتٍ لا حالتان (الجولة ٣ · V5): «عبث» تُهمةٌ لا تُقال إلا على فحصٍ
         جرى فانكسر، و«سليمة» شهادةٌ لا تُقال إلا على فحصٍ جرى فسلِم — وبينهما
         «غير متحقَّق» حين يتعذّر الفحصُ نفسُه. --}}
    @php $chainState = \App\Support\Platform\Audit::chainState($chain); @endphp
    <div class="kpi {{ ['ok' => '', 'bad' => 'bad', 'unknown' => 'wn'][$chainState] }}">
        <div class="lbl">🔗 سلامة السلسلة</div>
        <div class="val">{{ ['ok' => 'سلسلة سليمة', 'bad' => '⚠️ عبث', 'unknown' => '⚠️ غير متحقَّق'][$chainState] }}</div>
        <div class="sub">{{ $chainState === 'ok' ? $chain['label'] : $chain['why'] }}</div>
    </div>
    {{-- (WP-5.5 · §1.6) آخرُ فحصٍ كامل من تاريخ audit_verifications — الصفحةُ تقرأ
         التاريخَ ولا تُشغّل الفحص: verifyTail (ذيلٌ محدود) وحده على التحميل --}}
    @php $lv = $verifs->first(); @endphp
    <div class="kpi {{ $lv ? (['fail' => 'bad', 'warn' => 'wn'][$lv->result] ?? '') : '' }}">
        <div class="lbl">🕰️ آخر فحص كامل للسلسلة</div>
        @if ($lv)
            <div class="val">{{ ['ok' => '✅ سليمة', 'warn' => '⚠️ سليمة بملاحظات', 'fail' => '❌ فشل'][$lv->result] ?? $lv->result }}</div>
            <div class="sub">{{ \Illuminate\Support\Carbon::parse($lv->started_at)->format('Y-m-d H:i') }}
                · {{ $lv->mode === 'manual' ? 'يدويّ' : 'آليّ' }}
                · {{ number_format((int) $lv->checked_rows) }} قيد متحقق
                · <span class="mono ltr">{{ (int) $lv->duration_ms }}ms</span>@if ($lv->first_bad_id) · أول قيد متأثر <span class="mono ltr">#{{ $lv->first_bad_id }}</span>@endif</div>
            {{-- **حكمٌ مشروطٌ بلا تفسيرٍ أسوأُ من لا حكم** (الجولة ٣ · F9): كان
                 «⚠️ سليمة بملاحظات» يُعرض هنا وما الملاحظاتُ إلا في صفٍّ مخزَّنٍ
                 لا يُقرأ (جدولُ التاريخ لا يظهر إلا بفحصين فأكثر) — فيسأل
                 المدقّقُ «ما هذه الملاحظات؟» ولا جوابَ في المنتج. --}}
            @if ($lv->message && $lv->result !== 'ok')
                <div class="sub">📝 {{ $lv->message }}</div>
            @endif
        @else
            <div class="val">لم يُشغَّل بعد</div>
            <div class="sub">يجري أسبوعياً آلياً، وفوراً من مركز التشغيل ⚙️ — وكلُّ تشغيلٍ يؤرَّخ هنا</div>
        @endif
    </div>
    {{-- (WP-5.5 · §1.8 · ق٦) الاحتفاظ وصفٌ يُقرأ لا مقصٌّ يُنفَّذ — لا كودَ تقليمٍ لسجل التدقيق --}}
    <div class="kpi">
        <div class="lbl">🗄️ سياسة الاحتفاظ</div>
        <div class="val">{{ $retention['days'] > 0 ? $retention['days'] . ' يوماً (وصفاً)' : 'للأبد' }}</div>
        <div class="sub">{{ $retention['policy'] !== '' ? $retention['policy'] : 'وصفٌ معلَن لا مقصّ — لا تقليمَ آلياً لسجل التدقيق' }}
            @if (hub_is_owner())· <a href="{{ route('audit.coverage') }}">🧭 محلّل التغطية</a>@endif</div>
    </div>
</div>

@if ($verifs->count() > 1)
    {{-- تاريخُ الفحوص الأخيرة — سؤالُ §45: هل تُفحص السلسلة فعلاً أم يُوعد بفحصها؟ --}}
    <details class="au-vh">
        <summary class="btn ghost sm">🕰️ آخر {{ $verifs->count() }} فحوص ▾</summary>
        <ol class="se-log">
            @foreach ($verifs as $v)
                <li class="{{ ['ok' => 'ok', 'warn' => 'wn', 'fail' => 'bad'][$v->result] ?? '' }}"><time class="mono ltr">{{ \Illuminate\Support\Carbon::parse($v->started_at)->format('m-d H:i') }}</time>
                    <span><b>{{ ['ok' => 'سليمة', 'warn' => 'بملاحظات', 'fail' => 'فشل'][$v->result] ?? $v->result }}</b> {{ $v->mode === 'manual' ? 'يدويّ' : 'آليّ' }}<small>{{ \Illuminate\Support\Str::limit((string) $v->message, 90) }}@if ($v->first_bad_id) · <bdi class="mono ltr">#{{ $v->first_bad_id }}</bdi>@endif</small></span>
                    <span>{{ number_format((int) $v->checked_rows) }} قيد</span><bdi class="mono ltr">{{ (int) $v->duration_ms }}ms</bdi></li>
            @endforeach
        </ol>
    </details>
@endif

@if ($chainState !== 'ok')
    <div class="se-warn">
        <b>{{ $chainState === 'bad' ? '⚠️ سلسلة التدقيق مكسورة:' : '⚠️ لم يُتحقَّق من سلسلة التدقيق:' }}</b> {{ $chain['why'] }}
        {{-- كان الإرشادُ سطرَ طرفيةٍ لا يملكها صاحبُ استضافةٍ مشتركة — فالفاحصُ
             الوحيدُ لهذا الضمان لا يُشغَّل أبداً. الآن زرٌّ في مركز التشغيل. --}}
        <div class="sub">الشاشة تفحص الذيل فقط لأن فحص الجدول كاملاً لا يُحتمل مع كل فتحة —
            @if (hub_is_owner())
                <form method="POST" action="{{ route('ops.verifyaudit') }}" class="inline">@csrf
                    <button class="btn ghost xs">🔗 افحص السلسلة كاملةً الآن</button></form>
                لتحديد أول قيدٍ متأثّر ومدى الضرر.
            @else
                اطلب من مالك النظام فحصَ السلسلة كاملةً من مركز التشغيل ⚙️ لتحديد أول قيدٍ متأثّر ومدى الضرر.
            @endif
        </div>
    </div>
@endif

{{-- (WP-5.3) النظرةُ التنفيذية: ١٢ عدّاداً تجميعياً على المدى المختار —
     كلُّها فوق Audit::scopedQuery فلا يَعُدّ القارئُ ما لا يراه --}}
<div class="au-kp">@include('partials.cc.kpis', ['items' => $kpis])</div>

{{-- المدى الزمنيّ الموحّد — بدل حقلَي whereDate غير السارغابل --}}
@include('partials.timerange', ['range' => $range])

@php
    $activeView = $views->firstWhere('id', request('view'));
    $advOpen = collect(['severity', 'category', 'role', 'company', 'project', 'client',
        'request_id', 'sensitive', 'failed', 'changed', 'emergency'])
        ->contains(fn ($k) => request()->filled($k));
@endphp
<div class="au-ask">
    {{-- التحقيقاتُ المحفوظة (saved_views بوحدة 'audit') — احفظ السؤال لا الإجابة --}}
    <details class="ddwrap">
        <summary class="btn ghost sm ddsum">📑 {{ $activeView?->name ?? 'تحقيقاتي المحفوظة' }} ▾</summary>
        <div class="card ddpanel">
            @forelse ($views as $v)
                <div class="au-sv">
                    <a href="{{ $v->url() }}">{{ $v->name }}</a>
                    <form method="POST" action="{{ route('views.destroy', $v->id) }}" class="inline" data-confirm="حذف هذا التحقيق؟">
                        @csrf @method('DELETE')<button class="btn ghost xs" aria-label="حذف التحقيق {{ $v->name }}">✕</button></form>
                </div>
            @empty
                <div class="sub">لا تحقيقات محفوظة — رشّح واضبط المدى ثم احفظ السؤال باسم</div>
            @endforelse
            {{-- حقل الاستعلام يُملأ من العنوان لحظة الإرسال ليواكب آخرَ ما طُبِّق --}}
            <form method="POST" action="{{ route('views.store') }}" data-save-query class="au-sv">
                @csrf
                <input type="hidden" name="module" value="audit">
                <input type="hidden" name="query" value="{{ request()->getQueryString() }}">
                <label class="vh" for="inv-name">اسم التحقيق</label>
                <input class="inp" id="inv-name" name="name" maxlength="60" required placeholder="اسم التحقيق الحالي…">
                <button class="btn sm">💾 حفظ</button>
            </form>
        </div>
    </details>

    <form class="au-q" method="GET">
        {{-- المدى المختار يبقى مع كل بحث — كبسولاتُه فوق هذا النموذج --}}
        @foreach ($range->toQuery() as $trK => $trV)
            <input type="hidden" name="{{ $trK }}" value="{{ $trV }}">
        @endforeach
        @if (request('sort'))
            <input type="hidden" name="sort" value="{{ request('sort') }}">
            <input type="hidden" name="dir" value="{{ request('dir') }}">
        @endif
        <select class="inp" name="user" aria-label="المستخدم">
            <option value="">كل المستخدمين</option>
            @foreach ($users as $uid => $un)<option value="{{ $uid }}" @selected(request('user') === (string) $uid)>{{ $un }}</option>@endforeach
        </select>
        <select class="inp" name="action" aria-label="الإجراء">
            <option value="">كل الإجراءات</option>
            @foreach ($actions as $act)<option value="{{ $act }}" @selected(request('action') === $act)>{{ $act }}</option>@endforeach
        </select>
        <select class="inp" name="module" aria-label="الوحدة">
            <option value="">كل الوحدات</option>
            {{-- الوحدات المرئية للقارئ وحدها (WP-5.1) — الوحدة المحجوبة لا تُسمّى في المنسدلة --}}
            @foreach ($modules as $mk => $md)<option value="{{ $mk }}" @selected(request('module') === $mk)>{{ $md['label'] }}</option>@endforeach
        </select>
        <input class="inp ltr" aria-label="عنوان الشبكة" name="ip" value="{{ request('ip') }}" placeholder="IP">
        <input class="inp" type="search" aria-label="اسم السجل أو السبب" name="q" value="{{ request('q') }}" placeholder="اسم السجل أو السبب…">
        <button class="btn sm">بحث</button>
        @if (request()->query())<a class="btn ghost sm" href="{{ route('audit.index') }}">✕ مسح</a>@endif

        {{-- (WP-5.3) التحقيق المتقدّم — داخل details فلا يزدحم الجوّال --}}
        <details @if ($advOpen) open @endif>
            <summary class="btn ghost sm">🔎 تحقيق متقدّم ▾</summary>
            <div class="au-adv">
                <select class="inp" name="severity" aria-label="الشدّة">
                    <option value="">كل الشدّات</option>
                    @foreach (['info' => 'معلومة', 'notice' => 'ملحوظ', 'warning' => 'تحذير', 'high' => 'خطِر'] as $sk => $sl)
                        <option value="{{ $sk }}" @selected(request('severity') === $sk)>{{ $sl }}</option>
                    @endforeach
                </select>
                <select class="inp" name="category" aria-label="الفئة">
                    <option value="">كل الفئات</option>
                    @foreach ($categories as $ck => $cl)
                        <option value="{{ $ck }}" @selected(request('category') === $ck)>{{ $cl }}</option>
                    @endforeach
                </select>
                <select class="inp" name="role" aria-label="الدور">
                    <option value="">كل الأدوار</option>
                    @foreach ($roles as $rid => $rn)<option value="{{ $rid }}" @selected(request('role') === (string) $rid)>{{ $rn }}</option>@endforeach
                </select>
                <select class="inp" name="company" aria-label="الشركة">
                    <option value="">{{ \App\Support\Access\OneCompany::all() }}</option>
                    @foreach ($companies as $cid => $cn)<option value="{{ $cid }}" @selected(request('company') === (string) $cid)>{{ $cn }}</option>@endforeach
                </select>
                <select class="inp" name="project" aria-label="المشروع">
                    <option value="">كل المشاريع</option>
                    @foreach ($projects as $pid => $pn)<option value="{{ $pid }}" @selected(request('project') === (string) $pid)>{{ $pn }}</option>@endforeach
                </select>
                <select class="inp" name="client" aria-label="العميل">
                    <option value="">كل العملاء</option>
                    @foreach ($clients as $kid => $kn)<option value="{{ $kid }}" @selected(request('client') === (string) $kid)>{{ $kn }}</option>@endforeach
                </select>
                <input class="inp ltr mono" aria-label="معرّف الطلب" name="request_id" value="{{ request('request_id') }}" placeholder="معرّف الطلب rid">
                <label class="au-ck"><input type="checkbox" name="sensitive" value="1" @checked(request()->boolean('sensitive'))> حسّاس فقط</label>
                <label class="au-ck"><input type="checkbox" name="failed" value="1" @checked(request()->boolean('failed'))> فاشل أو مرفوض</label>
                <label class="au-ck"><input type="checkbox" name="changed" value="1" @checked(request()->boolean('changed'))> بيانات تغيّرت</label>
                <label class="au-ck"><input type="checkbox" name="emergency" value="1" @checked(request()->boolean('emergency'))> طوارئ</label>
            </div>
        </details>
    </form>
</div>

{{-- شريطُ الزمن: يومٌ يفصل يوماً، وكلُّ قيدٍ جملةٌ (من ← فعل ← بأي سجل) وتحتها ما كان وما صار --}}
@php $auDay = null; $auByTime = in_array(request('sort', 'time'), ['time', ''], true); @endphp
<table class="au-tape">
    {{-- رؤوسٌ قابلة للفرز عبر cc/th: scope="col" دائماً وaria-sort صادق (critic #13) --}}
    <thead><tr>
        @include('partials.cc.th', ['col' => 'time', 'label' => 'الوقت', 'default' => 'time'])
        @include('partials.cc.th', ['col' => 'user', 'label' => 'المستخدم', 'default' => 'time'])
        @include('partials.cc.th', ['col' => 'action', 'label' => 'الإجراء', 'default' => 'time'])
        @include('partials.cc.th', ['col' => 'module', 'label' => 'الوحدة', 'default' => 'time'])
        @include('partials.cc.th', ['col' => 'ip', 'label' => 'من أين', 'default' => 'time'])
    </tr></thead>
    <tbody>
    @forelse ($rows as $a)
        @php
            $diff = \App\Support\Platform\Audit::diff($a->module, $a->before ?? null, $a->after ?? null);
            if ($diff) \App\Support\Access\RecordReads::saw((string) $a->module, (string) $a->record_id, 'audit');   // «قبل ← بعد» يحمل قيمَ السجل
            // التصنيف: المخزّنُ للجديد، ومُترجِمُ القراءة (WP-5.2) للصفوف الأقدم من التطبيع
            $ac = ($a->severity ?? null)
                ? ['category' => $a->category, 'severity' => $a->severity]
                : hub_audit_class($a->action, $a->module, $a->before ?? null, $a->after ?? null, $a->name);
            $auAt = \Illuminate\Support\Carbon::parse($a->created_at);
            $auTone = $a->action === 'حذف' || $ac['severity'] === 'high' ? 'bad' : ($a->action === 'إضافة' ? 'ok' : (str_contains($a->action, 'تصدير') || str_contains($a->action, 'عرض سرّ') || $ac['severity'] === 'warning' ? 'wn' : ''));
        @endphp
        @if ($auByTime && $auDay !== $auAt->toDateString())
            @php $auDay = $auAt->toDateString(); @endphp
            <tr class="au-day"><th colspan="5" scope="rowgroup">{{ $auAt->isToday() ? 'اليوم' : ($auAt->isYesterday() ? 'أمس' : $auAt->locale('ar')->translatedFormat('l')) }} <bdi class="mono ltr">{{ $auDay }}</bdi></th></tr>
        @endif
        <tr class="{{ $auTone }}">
            {{-- (WP-5.4) الوقتُ رابطُ صفحة التفصيل — القيدُ كاملاً: الفرقُ والطلبُ والنزاهة --}}
            <td class="au-t" title="{{ $a->created_at }}"><a href="{{ route('audit.show', $a->id) }}"><bdi class="mono ltr">{{ $auByTime ? $auAt->format('H:i') : $auAt->format('m-d H:i') }}</bdi><span class="vh"> تفصيل القيد</span></a></td>
            <td class="au-u">{{ $a->user_name ?? '—' }}</td>
            <td class="au-a"><b>{{ $a->action }}</b><small title="الفئة والشدّة">{{ $categories[$ac['category']] ?? $ac['category'] }}</small></td>
            <td class="au-w">
                @if ($a->module && $a->record_id)
                    <a href="{{ route('m.show', [$a->module, $a->record_id]) }}"><b>{{ \Illuminate\Support\Str::limit($a->name, 44) ?: 'سجل' }}</b></a>
                @else
                    <b>{{ \Illuminate\Support\Str::limit($a->name, 44) ?: '—' }}</b>
                @endif
                @if ($a->module) <a class="au-m" href="{{ route('m.index', $a->module) }}">{{ hub_mod($a->module)['label'] ?? $a->module }}</a>@endif
                @if ($a->reason)<p>السبب: {{ \Illuminate\Support\Str::limit(\App\Support\Platform\Audit::reason($a->module, $a->reason), 70) }}</p>@endif
                @if (count($diff))
                    <ul class="au-df">@foreach (array_slice($diff, 0, 6) as $d)<li><span>{{ $d['label'] }}</span><del>{{ $d['from'] }}</del><i aria-label="صار">←</i><ins>{{ $d['to'] }}</ins></li>@endforeach</ul>
                    @if (count($diff) > 6)
                        <details><summary>و{{ count($diff) - 6 }} حقلاً آخر</summary>
                            <ul class="au-df">@foreach (array_slice($diff, 6) as $d)<li><span>{{ $d['label'] }}</span><del>{{ $d['from'] }}</del><i aria-label="صار">←</i><ins>{{ $d['to'] }}</ins></li>@endforeach</ul>
                        </details>
                    @endif
                @endif
            </td>
            <td class="au-i"><bdi class="mono ltr">{{ $a->ip ?: '—' }}</bdi>
                @if ($a->device)<small class="ltr" title="{{ $a->device }}">{{ \Illuminate\Support\Str::limit($a->device, 26) }}</small>@endif
                @if (empty($a->hash))<em title="قيدٌ بلا بصمة">بلا ختم</em>@endif
            </td>
        </tr>
    @empty
        <tr><td colspan="5" class="empty">لا سجلات تطابق المرشِّحات في هذا المدى</td></tr>
    @endforelse
    </tbody>
</table>
{{ $rows->links('partials.pagination_simple') }}

<details class="ax-hid"><summary>كيف يُقرأ هذا السجل؟</summary>
    <p class="sub">كل قيدٍ مختومٌ ببصمة <bdi class="mono ltr">sha256(البصمة السابقة | محتوى القيد)</bdi>، فتعديل صفٍّ مباشرةً في القاعدة يكسر كل ما بعده.
        السجل لا يُعدَّل ولا يُحذف من الواجهة، وتشمل السلسلة عمليات التصدير و<b>عرض الأسرار</b>.
        والفرق يعرض الحقول المتغيّرة وحدها، وقيم الأسرار وبصمات كلمات المرور تُخفى ولو ظهرت في القيد.</p>
</details>
@endsection
