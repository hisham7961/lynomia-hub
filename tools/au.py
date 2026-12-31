import os,re
os.chdir('/home/user/lynomia-hub/resources/views')
def w(p,s): open(p,'w').write(s.lstrip('\n'))
C=r"\Illuminate\Support\Carbon::parse"
# ═ audit/index ═
s=open('audit/index.blade.php').read()
s=s.replace('<div class="cards" style="margin-bottom:12px">\n    {{-- ثلاثُ','<div class="au-seal">\n    {{-- ثلاثُ').replace(' style="font-size:16px"','').replace('<div class="sub" style="margin-top:4px">📝','<div class="sub">📝')
s=s.replace('<details style="margin-bottom:12px">\n        <summary class="btn ghost sm" style="display:inline-block;cursor:pointer">','<details class="au-vh">\n        <summary class="btn ghost sm">')
a=s.index('        <div class="card pad0" style="margin-top:8px"><div class="tblwrap"><table class="tbl">\n            <thead>');b=s.index('        </table></div></div>\n    </details>')+len('        </table></div></div>\n')
s=s[:a]+r'''        <ol class="se-log">
            @foreach ($verifs as $v)
                <li class="{{ ['ok' => 'ok', 'warn' => 'wn', 'fail' => 'bad'][$v->result] ?? '' }}"><time class="mono ltr">{{ \Illuminate\Support\Carbon::parse($v->started_at)->format('m-d H:i') }}</time>
                    <span><b>{{ ['ok' => 'سليمة', 'warn' => 'بملاحظات', 'fail' => 'فشل'][$v->result] ?? $v->result }}</b> {{ $v->mode === 'manual' ? 'يدويّ' : 'آليّ' }}<small>{{ \Illuminate\Support\Str::limit((string) $v->message, 90) }}@if ($v->first_bad_id) · <bdi class="mono ltr">#{{ $v->first_bad_id }}</bdi>@endif</small></span>
                    <span>{{ number_format((int) $v->checked_rows) }} قيد</span><bdi class="mono ltr">{{ (int) $v->duration_ms }}ms</bdi></li>
            @endforeach
        </ol>
'''+s[b:]
s=s.replace('''<div class="card" style="border-color:var({{ $chainState === 'bad' ? '--bad' : '--wn, #E0A82E' }});margin-bottom:12px">''','''<div class="se-warn">''').replace('<div class="sub" style="margin-top:6px">الشاشة تفحص','<div class="sub">الشاشة تفحص')
s=s.replace('''@include('partials.cc.kpis', ['items' => $kpis])

{{-- المدى الزمنيّ الموحّد — بدل حقلَي whereDate غير السارغابل --}}
@include('partials.timerange', ['range' => $range])
''','''<div class="au-kp">@include('partials.cc.kpis', ['items' => $kpis])</div>

{{-- المدى الزمنيّ الموحّد — بدل حقلَي whereDate غير السارغابل --}}
@include('partials.timerange', ['range' => $range])
''')
s=s.replace('<div class="toolbar">\n    {{-- التحقيقاتُ','<div class="au-ask">\n    {{-- التحقيقاتُ').replace('<form class="filters" method="GET" style="flex:1">','<form class="au-q" method="GET">').replace('<details style="flex-basis:100%" @if','<details @if').replace('<summary class="btn ghost sm" style="display:inline-block;cursor:pointer">🔎','<summary class="btn ghost sm">🔎').replace('<div class="filters" style="margin-top:8px">','<div class="au-adv">').replace(' style="max-width:130px"','').replace(' style="max-width:160px"','').replace('<div style="display:flex;gap:6px;align-items:center;padding:4px 0">','<div class="au-sv">').replace(' style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"','').replace('<div class="sub" style="padding:4px 0">','<div class="sub">').replace('''data-save-query
                  style="display:flex;gap:6px;align-items:center;margin-top:8px;border-top:1px solid var(--brd);padding-top:8px;flex-wrap:wrap">''','data-save-query class="au-sv">').replace(' style="flex:1;min-width:130px"','')
for n,l in [('user','المستخدم'),('action','الإجراء'),('module','الوحدة'),('severity','الشدّة'),('category','الفئة'),('role','الدور'),('company','الشركة'),('project','المشروع'),('client','العميل')]:
    s=s.replace(f'<select class="inp" name="{n}">',f'<select class="inp" name="{n}" aria-label="{l}">')
s=s.replace('name="ip" value','aria-label="عنوان الشبكة" name="ip" value').replace('type="search" name="q"','type="search" aria-label="اسم السجل أو السبب" name="q"').replace('name="request_id" value','aria-label="معرّف الطلب" name="request_id" value').replace('class="chk sub"','class="au-ck"')
a=s.index('<div class="card pad0">\n    <div class="tblwrap"><table class="tbl">\n        {{-- رؤوسٌ')
s=s[:a]+r'''{{-- شريطُ الزمن: يومٌ يفصل يوماً، وكلُّ قيدٍ جملةٌ (من ← فعل ← بأي سجل) وتحتها ما كان وما صار --}}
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
                @if ($a->reason)<p>السبب: {{ \Illuminate\Support\Str::limit($a->reason, 70) }}</p>@endif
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
'''
w('audit/index.blade.php',s)
# ═ audit/show ═
s=open('audit/show.blade.php').read()
a=s.index("{{-- من فعل؟ --}}");inc=s[s.index("{{-- (WP-6.2)"):s.index("{{-- العلاقات --}}")]
rel=s[s.index("    @if (! $rid)\n        @include('partials.empty', ['icon' => '🕸️'"):s.index("</div>\n@endsection",s.index("{{-- العلاقات --}}"))]
rel=re.sub(r"@include\('partials\.empty', \['icon' => '🕸️', 'text' => '([^']*)'\]\)",r'<p class="se-calm">\1</p>',rel)
rel=rel.replace('<table class="mini">','<ul class="se-mini">').replace('</table>','</ul>').replace(' style="margin-top:6px"','')
rel=re.sub(r'<tr><td class="sub" style="width:130px">([^<]*)</td>',r'<li><span>\1</span>',rel)
rel=rel.replace('                    <td>','                    ').replace('</td></tr>','</li>')
s=s[:a]+r'''<div class="au-ev">
{{-- الفرقُ أولاً: ما كان وما صار، جنباً إلى جنب --}}
<section class="au-main">
    <p class="au-say"><b>@if ($a->user_id){{ $actor->name ?? 'مستخدم محذوف' }}@else النظام@endif</b>
        <span class="bdg {{ $a->action === 'حذف' ? 'bad' : ($a->action === 'إضافة' ? 'ok' : '') }}">{{ $a->action }}</span>
        @if ($modDef && $a->record_id)<a href="{{ route('m.show', [$a->module, $a->record_id]) }}">{{ $a->name ?: 'سجل' }}</a>@else<b>{{ $a->name ?: '—' }}</b>@endif
        <small>@if ($modDef)في <a href="{{ route('m.index', $a->module) }}">{{ $modDef['label'] }}</a>@elseif ($a->module){{ $a->module }} (وحدة نظامية)@else قيدٌ نظاميّ بلا وحدة@endif</small></p>
    @if ($a->reason)<p class="au-rs">السبب: {{ \App\Support\Platform\Redactor::text($a->reason) }}</p>@endif
    @if (count($diff))
        <div class="au-cmp"><div aria-hidden="true"><span></span><b>قبل</b><b>بعد</b></div>
            @foreach ($diff as $d)<dl><dt>{{ $d['label'] }}</dt><dd><span class="vh">قبل: </span><del>{{ $d['from'] }}</del></dd><dd><span class="vh">بعد: </span><ins>{{ $d['to'] }}</ins></dd></dl>@endforeach
        </div>
        <p class="se-foot">الحقول المتغيّرة وحدها. والمحجوبُ بقيود الحقل يُقال «تغيّر» ولا تُكشف قيمتاه.</p>
    @else
        <p class="se-calm">قيدٌ بلا فرق — إجراءٌ لا يحمل «قبل/بعد» (عرضٌ أو تصدير أو دخول مثلاً)</p>
    @endif

    <h3>ماذا كتب الطلبُ نفسُه أيضاً؟</h3>
'''+rel+r'''
</section>

<dl class="au-facts">
    <div><dt>من</dt><dd>@if ($a->user_id){{ $actor->name ?? 'مستخدم محذوف' }}@if ($actor?->deleted_at) <span class="bdg g">محذوف</span>@endif @else النظام <small>قيدٌ بلا مستخدم — طرفية أو مهمة مجدولة</small>@endif
        <small>{{ ['user' => 'مستخدم مصادَق', 'system' => 'النظام', 'guest' => 'زائر'][$a->actor_type ?? ''] ?? '' }}@if ($actor?->role_name) · {{ $actor->role_name }}{{ $actor->is_owner ? ' (مالك)' : '' }} · نطاق {{ ($actor->role_scope ?? 'all') === 'own' ? 'مشاريعه فقط' : 'كامل' }}@endif</small></dd></div>
    <div><dt>الشركة</dt><dd>@if ($a->company_id ?? null){{ $company ?? 'شركة محذوفة' }}@else<small>قيدٌ غيرُ منسوبٍ لشركة</small>@endif</dd></div>
    <div><dt>متى</dt><dd><bdi class="mono ltr">{{ \Illuminate\Support\Carbon::parse($a->created_at)->format('Y-m-d H:i:s') }}</bdi><small>{{ \Illuminate\Support\Carbon::parse($a->created_at)->diffForHumans() }}</small></dd></div>
    <div><dt>من أين</dt><dd>@if ($a->ip)<bdi class="mono ltr">{{ $a->ip }}</bdi>
            @if (! is_null($ipHits))
                @if ($ipHits < 3)<span class="bdg wn" title="قاعدة محرّك الخطر نفسُها: رُئي أقلَّ من ٣ مرات لهذا المستخدم (user_ips)">عنوان غير مألوف</span>
                @else<span class="bdg ok" title="رُئي {{ $ipHits }} مرة لهذا المستخدم">عنوان معتاد</span>@endif
            @endif
        @else<small>بلا عنوانٍ مسجَّل</small>@endif
        @if ($a->device)<small><bdi class="mono ltr">{{ $a->device }}</bdi></small>@endif</dd></div>
    <div><dt>الجلسة</dt><dd>@if ($a->session_id ?? null)<bdi class="mono ltr">{{ $a->session_id }}</bdi>
            @if ($session)<small>بدأت {{ \Illuminate\Support\Carbon::parse($session->started_at)->format('Y-m-d H:i') }} · آخر نشاط {{ \Illuminate\Support\Carbon::parse($session->last_seen_at)->format('Y-m-d H:i') }}@if ($session->revoked) · أُنهيت@endif</small>@endif
        @else<small>لم تُسجَّل جلسةٌ مع هذا القيد (API أو طرفية، أو قيدٌ أقدم من التطبيع)</small>@endif</dd></div>
    <div><dt>الطلب</dt><dd>@if ($rid)<a href="{{ route('system.trace', $rid) }}" title="أثرُ هذا الطلب عبر كل الطبقات"><bdi class="mono ltr">{{ $rid }}</bdi></a>@else<small>قيدٌ بلا معرّف طلب (كُتب قبل الترابط، أو من مهمة مجدولة)</small>@endif
        <small>@if ($srcLbl)المصدر: {{ $srcLbl }} <bdi class="mono ltr">({{ $a->source }})</bdi>@else المصدر لم يُسجَّل (قيدٌ أقدم من التطبيع)@endif. المسارُ لا يُخزَّن مع القيد.</small></dd></div>
    <div><dt>الدلالة الأمنية</dt><dd>
        @if ($secCode)
            @php [$secLabel, $secSev] = \App\Support\Security\SecurityEvents::CODES[$secCode]; @endphp
            {{ $secLabel }} <span class="bdg {{ \App\Support\Security\SecurityEvents::SEVERITY_TONE[$secSev] ?? 'g' }}">{{ ['info' => 'معلومة', 'notice' => 'ملحوظ', 'warning' => 'تحذير', 'high' => 'خطِر'][$secSev] ?? $secSev }}</span><small><bdi class="mono ltr">{{ $secCode }}</bdi></small>
        @else<small>ليس حدثاً أمنياً مصنَّفاً — قيدُ عملٍ اعتيادي.</small>@endif</dd></div>
</dl>
</div>

{{-- الختم: حلقةُ السابق ← حلقةُ هذا القيد --}}
<section class="au-chain {{ $verify['status'] === 'tampered' ? 'bad' : '' }}">
    <header><h3>النزاهة</h3><span class="bdg {{ $verify['tone'] }}">{{ $verify['label'] }}</span><p>{{ $verify['why'] }}</p></header>
    <div><span><b>بصمة سابقه</b><bdi class="mono ltr">{{ $a->prev_hash ?: '—' }}</bdi></span><i aria-hidden="true"></i><span><b>بصمة القيد</b><bdi class="mono ltr">{{ $a->hash ?: '—' }}</bdi></span></div>
    <p class="se-foot">تحقّقٌ موضعيّ لهذا القيد وحده. فحصُ السلسلة كاملاً لمركز التشغيل وأمر <bdi class="mono ltr">hub:audit-verify</bdi>.</p>
</section>

'''+inc+"@endsection\n"
w('audit/show.blade.php',s)
# ═ coverage ═
s=open('audit/coverage.blade.php').read()
s=s.replace('<div class="cards" style="margin-bottom:12px">','<div class="au-seal">').replace('''    <div class="card" style="border-color:var(--bad);margin-bottom:12px">''','''    <div class="se-warn">''').replace(' style="margin-top:4px"','')
a=s.index('<div class="card" style="margin-bottom:12px">\n    <h3>🕳️')
b=s.index('<div class="card" style="margin-top:12px">\n    <h3>كيف')
q=s[b:].replace('<div class="card" style="margin-top:12px">\n    <h3>كيف يُقرأ هذا التحليل؟</h3>\n    <div class="sub" style="line-height:2">','<details class="ax-hid"><summary>كيف يُقرأ هذا التحليل؟</summary>\n    <div class="sub">').replace('    </div>\n</div>','    </div>\n</details>')
s=s[:a]+r'''<section class="se-sec"><header><h3>الثغراتُ المعروفة</h3></header>
    <ul class="au-gaps">
        @foreach ($report['gaps'] as $g)
            <li class="{{ ['closed' => 'ok', 'partial' => 'wn', 'open' => 'bad'][$g['state']] ?? '' }}"><i aria-hidden="true"></i><em>{{ ['closed' => 'مغلقة', 'partial' => 'جزئية', 'open' => 'مفتوحة'][$g['state']] ?? $g['state'] }}</em><b>{{ $g['title'] }}</b><p>{{ $g['note'] }}</p></li>
        @endforeach
    </ul></section>

{{-- خريطةُ الكتالوج الأمنيّ: كلُّ كودٍ خليّةٌ لونُها درجةُ إثباته، ويُفتح دليلُها. ما يحتاج عيناً أولاً --}}
<section class="se-sec"><header><h3>خريطة التغطية</h3><p class="au-key"><span class="wn">يحتاج مراجعة</span><span>مشتق</span><span class="ok">مغطّى</span></p></header>
    <ul class="au-map">
        @forelse (collect($report['events'])->sortBy(fn ($e) => ['review' => 0, 'derived' => 1, 'proven' => 2][$e['status']] ?? 3) as $code => $e)
            <li class="{{ ['proven' => 'ok', 'derived' => '', 'review' => 'wn'][$e['status']] }}"><details>
                <summary><b>{{ $e['label'] }}</b><bdi class="mono ltr">{{ $code }}</bdi><span>{{ ['proven' => 'مغطّى', 'derived' => 'مشتق', 'review' => 'يحتاج مراجعة'][$e['status']] }}، شدّة {{ ['info' => 'معلومة', 'notice' => 'ملحوظ', 'warning' => 'تحذير', 'high' => 'خطِر'][$e['severity']] ?? $e['severity'] }}</span></summary>
                <ul>@foreach ($e['actions'] as $a)<li><b>{{ $a['action'] }}</b> ({{ ['proven' => 'مغطّى', 'derived' => 'مشتق', 'review' => 'يحتاج مراجعة'][$a['status']] }}) — {{ $a['why'] }}</li>@endforeach</ul>
            </details></li>
        @empty
            <li class="se-calm">لا كتالوجَ أمنياً — SecurityEvents::CODES فارغ</li>
        @endforelse
    </ul></section>

'''+q
w('audit/coverage.blade.php',s)
# ═ activity ═
w('activity/index.blade.php',r'''
@extends('layouts.app')
@section('title', 'نشاط الموظفين')
@section('content')
@php $onlineNow = collect($rows)->where('online', true)->count(); @endphp
@include('partials.pagehead', ['icon' => '🕵️', 'title' => 'نشاط الموظفين', 'crumb' => 'النظام',
    'sub' => 'من نشاط النظام نفسه وداخله فقط: من متصلٌ الآن، وامتدادُ يومه من أول فتحٍ إلى آخر ظهور'])
<p class="se-sum"><b>{{ $onlineNow }}</b> متصل الآن من {{ count($rows) }}</p>
{{-- كلُّ شخصٍ مسارُ يومٍ من ٢٤ ساعة: يبدأ عند أول فتحٍ وينتهي عند آخر ظهور --}}
<ul class="au-pres">
    <li class="au-hrs" aria-hidden="true"><span></span><i>@foreach ([0, 6, 12, 18, 24] as $h)<s>{{ $h }}:00</s>@endforeach</i></li>
    @foreach ($rows as $r)
        @php
            $last = $r->last ? \Illuminate\Support\Carbon::parse($r->last) : null;
            $first = $r->first ? \Illuminate\Support\Carbon::parse($r->first) : null;
            $pct = fn ($c) => round(($c->hour * 60 + $c->minute) / 14.4, 2);
            $f = $first ? $pct($first) : null;
            $t = $first && $last && $last->isSameDay($first) ? max($f + .8, $pct($last)) : ($f !== null ? $f + .8 : null);
        @endphp
        <li class="{{ $r->online ? 'on' : '' }}">
            <span><b>{{ $r->u->name }}</b>@if (hub_is_owner($r->u)) <em>مالك</em>@endif
                <small>@if ($r->online)متصل الآن@elseif ($last)<span title="{{ $r->last }}">آخر ظهور منذ {{ $last->diffForHumans(null, true) }}</span>@else لم يدخل بعد@endif</small></span>
            <i class="au-day24">@if ($f !== null)<s style="inset-inline-start:{{ $f }}%;width:{{ min(100 - $f, $t - $f) }}%"></s><span class="vh">أول فتح {{ $first->format('H:i') }}</span>@else<small>لم يفتح النظام اليوم</small>@endif</i>
            <p>@if ($first)<bdi class="mono ltr">{{ $first->format('H:i') }}</bdi> ← <bdi class="mono ltr">{{ $last?->format('H:i') }}</bdi>@elseif ($last)<bdi class="mono ltr">{{ $last->format('Y-m-d H:i') }}</bdi>@endif
                <small>{{ (int) $r->visits }} زيارة، {{ (int) $r->actions }} فعل اليوم</small></p>
            <a class="btn ghost xs" href="{{ route('activity.show', $r->u->id) }}">التفاصيل<span class="vh"> {{ $r->u->name }}</span></a>
        </li>
    @endforeach
</ul>
@endsection
''')
w('activity/show.blade.php',r'''
@extends('layouts.app')
@section('title', 'نشاط — ' . $u->name)
@section('content')
@include('partials.pagehead', ['icon' => '🕵️', 'title' => $u->name, 'crumb' => 'نشاط الموظفين', 'crumbUrl' => route('activity.index'),
    'sub' => 'آخر ١٤ يوماً', 'back' => route('activity.index'), 'backLabel' => 'كل الموظفين'])

{{-- مخاطر النشاط الأمني — بطاقة منفصلة تماماً عن أرقام العمل (WP-7.1، spec §46):
     الدرجة من Risk::activity وحده، بمكونات معلنة لا صندوق أسود، ولا تدخل في أي شاشة أداء --}}
<section class="au-risk {{ $risk['tone'] }}">
    <div class="au-dial"><b>{{ $risk['score'] }}<small>/100</small></b><span>نسبة الشك بالمستخدم<br>{{ $risk['tone'] === 'bad' ? 'مرتفعة — راجع التفاصيل' : ($risk['tone'] === 'wn' ? 'متوسطة — راقب' : 'طبيعية') }}</span></div>
    <div><h3>مخاطر النشاط الأمني <small>معزولة عن أرقام الأداء</small></h3>
        <dl>
            <div><dt>معدل التلاعب</dt><dd>{{ $risk['tamper'] }}%</dd><dd>{{ $risk['strange'] }} دخول شاذ و{{ $risk['failed'] }} محاولة فاشلة من {{ $risk['logins'] + $risk['failed'] }}</dd></div>
            <div><dt>أجهزة مختلفة</dt><dd>{{ $risk['devices'] }}</dd><dd>عبر {{ $risk['logins'] }} دخول و{{ $risk['ips'] }} عنوان شبكة</dd></div>
            <div class="{{ $risk['night_h'] > 0 ? 'hot' : '' }}"><dt>الساعات المريبة (٠٠–٠٦)</dt><dd>{{ $risk['night_h'] }}</dd><dd>ساعة بعد منتصف الليل</dd></div>
        </dl>
        <details><summary>مِمَّ تتكوّن نسبة الشك؟</summary><ul>@foreach ($risk['parts'] as $plabel => $pv)<li>{{ $plabel }} <b>{{ $pv }}</b></li>@endforeach</ul></details></div>
</section>

{{-- الجانب العملي: ساعات العمل وحدها — لا درجة أمنية هنا (فصل §46) --}}
<section class="se-sec">
    <header><h3>ساعات العمل الفعلية <small>من فتح الحساب</small></h3>
        <p><b>{{ $work['in_h'] }}</b> ساعات داخل الدوام ({{ $work['start'] }}–{{ $work['end'] }})، <b>{{ $work['out_h'] }}</b> ساعات خارج الدوام</p></header>
    @php $m = fn ($t) => round(((int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2)) / 14.4, 2); $ws = $m($work['start']); $we = $m($work['end']); @endphp
    <ul class="au-pres au-days" style="--a:{{ $ws }}%;--b:{{ $we }}%">
        <li class="au-hrs" aria-hidden="true"><span></span><i>@foreach ([0, 6, 12, 18, 24] as $h)<s>{{ $h }}:00</s>@endforeach</i></li>
        @forelse ($days as $d => $row)
            @php $f = $m(substr($row['first'], 11, 5)); $t = max($f + .8, $m(substr($row['last'], 11, 5))); @endphp
            <li><span><bdi class="mono ltr">{{ $d }}</bdi></span>
                <i class="au-day24"><s style="inset-inline-start:{{ $f }}%;width:{{ min(100 - $f, $t - $f) }}%"></s></i>
                <p><b>{{ $row['minutes'] }}</b> دقيقة نشاط <small><bdi class="mono ltr">{{ substr($row['first'], 11, 5) }}</bdi> ← <bdi class="mono ltr">{{ substr($row['last'], 11, 5) }}</bdi>، {{ $row['visits'] }} زيارة، {{ $row['actions'] }} فعل</small></p></li>
        @empty
            <li class="se-calm">لا نشاط مسجل بعد</li>
        @endforelse
    </ul>
    <p class="se-foot">الخلفيةُ الداكنة حدودُ الدوام من الإعدادات. دقائق النشاط سلالُ ٥ دقائق فيها استخدام فعلي، لا مجرد جلسة مفتوحة.</p>
</section>

<div class="se-duo">
    <section class="se-sec"><header><h3>الصفحات الأكثر زيارة</h3></header>
        <ul class="au-top">
            @php $mx = max(1, (int) collect($topPages)->max('c')); @endphp
            @foreach ($topPages as $p)<li style="--p:{{ round($p->c / $mx * 100) }}%"><bdi class="mono ltr">{{ $p->path }}</bdi><b>{{ $p->c }}</b></li>@endforeach
        </ul></section>

    <section class="se-sec"><header><h3>الأجهزة وعناوين الشبكة</h3></header>
        <ol class="se-mini">
            @foreach ($devices as $d)<li><bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($d->device, 60) }}</bdi><span><bdi class="mono ltr">{{ $d->ip }}</bdi> · <bdi class="mono ltr">{{ substr($d->created_at, 5, 11) }}</bdi></span></li>@endforeach
        </ol>
        <p class="au-ips">العناوين المعروفة:
            @foreach ($ips as $ip)<span class="bdg {{ $ip->hits >= 3 ? 'ok' : 'wn' }}" title="{{ $ip->hits >= 3 ? 'مكان معتاد' : 'عنوان جديد' }}"><bdi class="mono ltr">{{ $ip->ip }}</bdi> × {{ $ip->hits }}</span>@endforeach</p>
        @if (count($suspects))
            <div class="se-warn"><b>دخول مريب ({{ $suspectsN }}){{ $suspectsN > 10 ? ' — معروضٌ منها الأحدثُ:' : ':' }}</b>
                <ul>@foreach ($suspects as $s)<li><bdi class="mono ltr">{{ $s->created_at }}</bdi> — <bdi class="mono ltr">{{ $s->ip }}</bdi></li>@endforeach</ul></div>
        @endif</section>
</div>

{{-- الأثر الخام مطويّ افتراضاً (spec §5.8): يُفتح عند حاجة تحقيق فقط — لا يُسكب --}}
<section class="se-sec">
    <header><h3>مسار التنقل داخل النظام</h3></header>
    @if (count($trail))
        <details class="au-trail"><summary class="btn ghost sm">عرض أثر الزيارات الخام ({{ $trailN }}){{ $trailN > 120 ? ' — معروضٌ منها الأحدثُ' : '' }}</summary>
            <ol tabindex="0" aria-label="أثر الزيارات">
                @foreach ($trail as $v)<li><bdi class="mono ltr">{{ substr($v->at, 5, 11) }}</bdi><bdi class="mono ltr">{{ $v->path }}</bdi></li>@endforeach
            </ol></details>
    @else
        <p class="se-calm">لا زيارات مسجلة بعد — يتجمّع المسار تلقائياً مع استخدام النظام</p>
    @endif
</section>
@endsection
''')
# ═ alerts ═
s=open('alerts/center.blade.php').read()
s=s.replace('<div class="sub">قواعدُ النافذة («X خلال Y دقيقة») بحالتها: مُطلقٌ → مُقَرٌّ به → تعافى — الإقرارُ يُسكِت الجرسَ والعدّادُ يستمرّ حتى يزول الشرط. رادارُ «ينتهي قريباً» شاشةٌ أخرى (<a href="{{ route(\'alerts\') }}">التنبيهات الزمنية</a>)</div>','<div class="sub">الإقرارُ يُسكِت الجرسَ، والعدّادُ يستمرّ حتى يزول الشرط. وما ينتهي قريباً في <a href="{{ route(\'alerts\') }}">التنبيهات الزمنية</a></div>')
s=s.replace("@include('partials.cc.kpis', ['items' => [","<div class=\"se-kp\">@include('partials.cc.kpis', ['items' => [").replace("'tone' => 'ok'],\n]])","'tone' => 'ok'],\n]])</div>")
s=s.replace('''<div class="card">
    <div class="crow" style="justify-content:space-between;flex-wrap:wrap;gap:8px">
        <h3 style="margin:0">🧾 التنبيهات</h3>
        <form method="GET" class="crow" style="gap:6px;flex-wrap:wrap">''','''<div class="se-tools">
        <h3>التنبيهات <small>×N مراتُ الرصد في هذه النوبة، والتعافي آليٌّ كلَّ ٥ دقائق</small></h3>
        <form method="GET" class="se-flt">''')
a=s.index('    <div class="sub" style="margin:4px 0 10px">العدّادُ');
s=s[:a]+r'''<ul class="au-bells">
    @forelse ($rows as $ai)
        <li class="{{ $ai->status }} {{ \App\Support\Platform\Severity::tone($ai->severity) }}">
            <div class="au-n"><b>×{{ max(1, (int) $ai->count) }}</b><span>{{ \App\Support\Platform\Severity::label($ai->severity) }}</span></div>
            <div><b>{{ $ai->title }}</b>
                <p>@if ($ai->rule_id && isset($ruleNames[$ai->rule_id]))القاعدة: {{ $ruleNames[$ai->rule_id] }}@endif @if ($ai->subject)، الموضوع: <bdi class="mono ltr">{{ $ai->subject }}</bdi>@endif</p>
                {{-- عمرُ النوبة ثلاثُ محطات: أُطلق ← أُقرّ ← تعافى --}}
                <ol><li class="on">{{ $acStatuses['triggered'] }} <small>{{ \Illuminate\Support\Carbon::parse($ai->first_at)->diffForHumans() }}</small></li>
                    <li class="{{ $ai->acknowledged_at ? 'on' : '' }}">{{ $acStatuses['acknowledged'] }} <small>{{ $ai->acknowledged_at ? \Illuminate\Support\Carbon::parse($ai->acknowledged_at)->diffForHumans() : '—' }}</small></li>
                    <li class="{{ $ai->resolved_at ? 'on' : '' }}">{{ $acStatuses['resolved'] }} <small>{{ $ai->resolved_at ? \Illuminate\Support\Carbon::parse($ai->resolved_at)->diffForHumans() : 'آخر رصد ' . \Illuminate\Support\Carbon::parse($ai->last_at)->diffForHumans() }}</small></li></ol></div>
            <div class="se-act">
                @if (! empty($isOwner))
                    @if ($ai->status === 'triggered')
                        <form method="POST" action="{{ route('alerts.ack', $ai->id) }}">@csrf
                            <button class="btn sm" type="submit" title="يُسكِت الجرسَ ويُبقي العدّاد">👁️ إقرار</button>
                        </form>
                    @endif
                    @if ($ai->incident_id)
                        <a class="btn ghost sm" href="{{ route('m.show', ['incidents', $ai->incident_id]) }}">🚨 الحادثة</a>
                    @elseif ($ai->status !== 'resolved')
                        <form method="POST" action="{{ route('alerts.incident', $ai->id) }}">@csrf
                            <button class="btn ghost sm" type="submit">🚨 افتح حادثة</button>
                        </form>
                    @endif
                @endif
            </div>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => ($st !== '' || $sev !== '') ? 'لا تنبيهات بهذه التصفية' : 'لا تنبيهات نافذية بعد — تُكتب حين تُطلِق قاعدةٌ ذاتُ مصدرٍ مسمّى (تُنشأ من وحدة «قواعد التنبيه» بحقلَي المصدر والنافذة)، والتقييمُ كلَّ ٥ دقائق'])</li>
    @endforelse
</ul>
{{ $rows->links('partials.pagination') }}
@endsection
'''
w('alerts/center.blade.php',s)
s=open('alerts/index.blade.php').read()
s=s.replace("'رادار تلقائي يمسح حقول الانتهاء والتجديد والاستحقاق في الوحدات، ووثائقَ السجلات معها — نافذةٌ واحدة: '","'حقولُ الانتهاء والتجديد والاستحقاق ووثائقُ السجلات: '")
a=s.index("@foreach ([[");b=s.index("@if (! $late->count()")
s=s[:a]+r'''{{-- خطُّ عدٍّ تنازليّ: ما فات ← هذا الأسبوع ← لاحقاً، والرقمُ أيامُه --}}
<div class="au-cd">
@foreach ([['🔴 متأخر — انتهى فعلاً', $late, 'bad'], ['🟠 خلال ٧ أيام', $week, 'wn'], ['🟡 لاحقاً', $month, 'g']] as [$title, $set, $tone])
    @if ($set->count())
        <section class="{{ $tone }}">
            <h3>{{ $title }} <span class="bdg {{ $tone }}">{{ $set->count() }}</span></h3>
            <ul>
                @foreach ($set as $i)
                    <li><a href="{{ hub_expiry_url($i) }}">
                        <span class="au-dn">@if ($i['days'] === 0)<b>اليوم</b>@else<b>{{ abs($i['days']) }}</b><small>{{ $i['days'] < 0 ? 'يوم تأخير' : 'يوم باقٍ' }}</small>@endif</span>
                        <span><b>{{ \Illuminate\Support\Str::limit($i['name'], 40) }}</b><small>{{ $i['flabel'] }} · {{ $i['mlabel'] }}</small><bdi class="mono ltr">{{ $i['date'] }}</bdi></span></a></li>
                @endforeach
            </ul>
        </section>
    @endif
@endforeach
</div>
'''+s[b:].replace('<div class="card"><div class="empty"><span class="big">😌</span>','<div class="se-calm">').replace("    </div></div>\n@endif","    </div>\n@endif")
w('alerts/index.blade.php',s)
# ═ features ═
s=open('features/index.blade.php').read()
a=s.index("{{-- بطاقاتُ الملخّص");
s=s[:a].replace('مصدرُ الحقيقةِ الواحد لِما تدعمه المنصّة وحالتِه — مُفعَّلٌ/جاهزٌ/مؤجَّلٌ/غيرُ مُهيَّأ. <b>التوافرُ والصلاحيةُ فحصان مستقلّان.</b>','ما تدعمه المنصّة وحالُه الآن. التوافرُ والصلاحيةُ فحصان مستقلّان.')+r'''{{-- الشريطُ قسمةُ القدرات على حالاتها — وكلُّ حالةٍ مرشِّح. الأرقامُ من `FeatureRegistry::counts` --}}
<nav class="au-st" aria-label="حالات القدرات">
    @foreach (FeatureStatus::ALL as $st)
        @php $n = $counts[$st] ?? 0; @endphp
        <a class="{{ FeatureStatus::tone($st) }}" style="flex-grow:{{ max(1, $n) }}" href="{{ route('features.index', ['status' => $status === $st ? null : $st]) }}" @if ($status === $st) aria-current="true" @endif><b>{{ $n }}</b><span>{{ FeatureStatus::icon($st) }} {{ FeatureStatus::labelAr($st) }}</span></a>
    @endforeach
</nav>

<form method="GET" action="{{ route('features.index') }}" class="us-bar au-ff" data-noguard>
    <input class="inp" id="fq" type="search" name="q" value="{{ $q }}" placeholder="اسم · مفتاح · مجال · حالة · مزوّد" aria-label="بحث في القدرات" autocomplete="off">
    <select class="inp" id="fdomain" name="domain" aria-label="المجال">
        <option value="">كل المجالات</option>
        @foreach ($domains as $dk => $d)<option value="{{ $dk }}" @selected($domain === $dk)>{{ $d['icon'] }} {{ $d['label_ar'] }}</option>@endforeach
    </select>
    <select class="inp" id="fstatus" name="status" aria-label="الحالة">
        <option value="">كل الحالات</option>
        @foreach ($statuses as $st)<option value="{{ $st }}" @selected($status === $st)>{{ FeatureStatus::labelAr($st) }}</option>@endforeach
    </select>
    <select class="inp" id="fflag" name="flag" aria-label="مرشّح">
        <option value="">بلا مرشّح</option>
        <option value="toggleable" @selected($flag === 'toggleable')>قابلٌ للتبديل</option>
        <option value="invariant" @selected($flag === 'invariant')>ثابتٌ نظاميّ</option>
        <option value="external" @selected($flag === 'external')>اعتمادٌ خارجيّ</option>
        <option value="mobile" @selected($flag === 'mobile')>خلفيّةُ جوالٍ جاهزة</option>
        <option value="configurable" @selected($flag === 'configurable')>يحتاج تهيئة</option>
    </select>
    <button class="btn sm" type="submit">تطبيق</button>
    @if ($q !== '' || $domain !== '' || $status !== '' || $flag !== '')
        <a class="btn ghost sm" href="{{ route('features.index') }}">مسح</a>
    @endif
    <span class="sub">عرض <b>{{ $shown }}</b> قدرة{{ $shown === 0 ? '' : 'اً' }}.</span>
</form>

<div class="au-doms">
@forelse ($groups as $dk => $g)
    <section>
        <h3>{{ $g['meta']['label_ar'] ?? $dk }} <small>{{ count($g['features']) }}</small></h3>
        <ul>
            @foreach ($g['features'] as $key => $f)
                <li class="{{ FeatureStatus::tone($f['status']) }}"><a href="{{ route('features.show', $key) }}" title="{{ $f['title_en'] }} · {{ $key }}">
                    <i aria-hidden="true"></i><b>{{ $f['title_ar'] }}</b>
                    <span>{{ FeatureStatus::labelAr($f['status']) }}@if ($f['toggleable_now'])، قابلٌ للتبديل@endif</span>
                    @if (! $f['available'] && ($f['reason'] ?? '') !== '')<small>{{ \Illuminate\Support\Str::limit($f['reason'], 70) }}</small>@endif
                    <bdi class="mono ltr">{{ $key }}</bdi></a></li>
            @endforeach
        </ul>
    </section>
@empty
    <p class="se-calm">لا قدرةَ تطابق المرشّح.</p>
@endforelse
</div>
@endsection
'''
w('features/index.blade.php',s)
s=open('features/detail.blade.php').read()
s=s.replace('<div class="grid" style="grid-template-columns:2fr 1fr;gap:16px;align-items:start">\n    <div>','<div class="au-cap">\n    <div>')
s=s.replace('''        <div class="card">
            <div class="crow" style="gap:8px;align-items:center;flex-wrap:wrap">''','''        <section class="au-now">
            <div class="se-hd">''',1).replace(' style="font-size:13px"','')
s=re.sub(r"<div class=\"sub\" style=\"margin-top:8px\"><b>لماذا","<p><b>لماذا",s).replace("{{ $f['reason'] }}</div>@endif","{{ $f['reason'] }}</p>@endif").replace("<div style=\"margin-top:8px\">{{ $f['desc_ar'] }}</div>","<p>{{ $f['desc_ar'] }}</p>")
i=s.index("        {{-- التبديلُ الآمن");s=s[:i].rstrip();assert s.endswith('</div>');s=s[:-6]+"</section>\n\n        {{-- التبديلُ الآمن"+open('features/detail.blade.php').read().split("        {{-- التبديلُ الآمن",1)[1]
s=s.replace('''            <div class="card" style="margin-top:12px">
                <h3>🎚️ التبديل</h3>
                <div class="sub" style="margin-bottom:8px">قدرةٌ اختياريّةٌ — إطفاؤها يجعل مسارَها يفشل بأمان (لا تسريب). يُكتب عبر مركز الإعدادات (كاتبٌ واحد + تاريخ + تدقيق).</div>''','''            <section class="se-sec">
                <header><h3>التبديل <small>إطفاؤها يجعل مسارَها يفشل بأمان، ويُكتب في التاريخ والتدقيق</small></h3></header>''')
s=s.replace(''' class="crow" style="gap:8px;align-items:end;flex-wrap:wrap"
                      data-confirm''',''' class="au-tg"
                      data-confirm''').replace('<div style="flex:1;min-width:160px">','<div>')
a=s.index("                </form>\n            </div>")+len("                </form>\n");s=s[:a]+"            </section>"+s[a+len("            </div>"):]
a=s.index("            <div class=\"card\" style=\"margin-top:12px\">\n                <h3>🔗 الاعتماديّات");b=s.index("        {{-- التاريخُ")
s=s[:a]+r'''            <section class="se-sec"><header><h3>الاعتماديّات</h3></header>
                {{-- ما تتكئ عليه ← هي ← ما يتكئ عليها --}}
                <div class="au-deps">
                    <ul>
                        @foreach ($blockers['blocking'] as $b)<li class="wn"><a href="{{ route('features.show', $b['key']) }}">{{ $b['title'] }}</a><small>حاجزٌ إلزاميّ: {{ FeatureStatus::labelAr($b['status']) }}</small></li>@endforeach
                        @foreach ($f['depends'] as $dep)<li><a href="{{ route('features.show', $dep) }}">{{ \App\Support\Platform\FeatureRegistry::title($dep) }}</a><small>يتوقّف عليها</small></li>@endforeach
                        @foreach ($f['external_depends'] ?: [] as $x)<li class="ext">{{ $x }}<small>نظامٌ خارجيّ مطلوب</small></li>@endforeach
                        @if (($f['provider'] ?? '') !== '')<li class="ext">{{ $f['provider'] }}<small>المزوّد</small></li>@endif
                    </ul>
                    <b>{{ $f['title_ar'] }}</b>
                    <ul>@forelse ($dependents ?: [] as $d)<li><a href="{{ route('features.show', $d['key']) }}">{{ $d['title'] }}</a><small>تعتمد عليها</small></li>@empty<li class="none">لا قدرةَ تعتمد عليها</li>@endforelse</ul>
                </div></section>
        @endif

'''+s[b:]
s=s.replace('''            <div class="card" style="margin-top:12px">
                <h3>🕘 آخرُ تغيير</h3>''','''            <section class="se-sec"><header><h3>آخرُ تغيير</h3></header>''').replace('''لم تُبدَّل بعد — على افتراضيّها (مُفعَّلة).</div>
                @endif
            </div>''','''لم تُبدَّل بعد — على افتراضيّها (مُفعَّلة).</div>
                @endif
            </section>''').replace('''    <div class="card">
        <h3>الحقائق</h3>''','''    <aside class="au-spec">
        <h3>الحقائق</h3>''').replace('''<div style="display:flex;gap:8px;padding:6px 0;border-top:1px solid var(--ln)"><span class="sub" style="flex:none;width:96px">' . e($label) . '</span><span style="flex:1;min-width:0">' . $value . '</span></div>''','''<div><span>' . e($label) . '</span><b>' . $value . '</b></div>''').replace(' style="font-size:12px"','').replace(' style="font-size:11px"','')
i=s.rindex("    </div>\n</div>\n@endsection");s=s[:i]+"    </aside>\n</div>\n@endsection\n"
w('features/detail.blade.php',s)
# ═ control ═
s=open('control/index.blade.php').read()
s=s.replace("@include('partials.cc.kpis', ['items' => $ccShown","<div class=\"au-six\">@include('partials.cc.kpis', ['items' => $ccShown").replace("])->all()])\n","])->all()])</div>\n",1).replace('<div style="margin:8px 0">@include(\'partials.cc.freshness\'','<div class="se-foot">@include(\'partials.cc.freshness\'').replace('<div class="sub" style="margin-bottom:10px">\n        بطاقات','<div class="se-foot">\n        بطاقات')
a=s.index('<div class="card" style="margin-top:12px">\n    <h3 class="cardtitle">\n        🚨');b=s.index("    @empty\n",a);c=s.index('<div class="card" style="margin-top:12px">\n    <h3 class="cardtitle">من أين')
s=s[:a]+r'''<section class="se-sec">
    <header><h3>يستدعي تدخّلك</h3>
        <p>@if ($ccCount('حرج') > 0)<b class="bad">{{ $ccCount('حرج') }}</b> حرج @endif @if ($ccCount('مهم') > 0)<b>{{ $ccCount('مهم') }}</b> مهم @endif @if ($ccCount('اطّلاع') > 0)<b>{{ $ccCount('اطّلاع') }}</b> للاطّلاع@endif</p></header>
    {{-- (§29) قائمةٌ مُعلَنةٌ للتقنيات المساعدة بـrole لأن CSS يُسقط دلالتها --}}
    <ol class="au-tri" role="list" aria-label="بنودُ التدخّل">
    @forelse ($queue as $it)
        <li role="listitem" class="{{ $ccSevTone[$it['sev']] ?? '' }}">
            <div><b>{{ $it['title'] }}</b>
                <p>{{ $it['why'] }}</p>
                @if (! empty($it['fix']))<p class="se-do"><b>التوصية:</b> {{ $it['fix'] }}</p>@endif
                {{-- «رُصد» و«المسؤول» يُكتبان إن وُجدا فقط: نموذجُ الصحّة لقطةٌ بلا
                     ذاكرةِ «منذ متى»، والتنبيهُ لا يُسنَد إلى شخص — و«الآن» أو
                     مسؤولٌ مفترَضٌ في مكان الغياب كذبٌ صغير يُبنى عليه قرار. --}}
                <small>@if (! empty($it['detected']))رُصد <span title="{{ $it['detected'] }}">{{ \Illuminate\Support\Carbon::parse($it['detected'])->diffForHumans() }}</span>@else لا تاريخَ رصدٍ محفوظ@endif @if (! empty($it['owner'])) · المسؤول: {{ $it['owner'] }}@endif · <bdi class="mono ltr">{{ $it['key'] }}</bdi></small></div>
            <span class="au-sev">{{ $it['sev'] }}@if (! empty($it['type']))<small>{{ AttentionQueue::TYPE_LABELS[$it['type']] ?? $it['type'] }}</small>@endif @if (($it['state'] ?? 'open') === 'ack')<small>مُقَرّة</small>@endif</span>
            <a class="btn {{ $it['sev'] === 'حرج' ? 'p' : '' }} sm" href="{{ $it['url'] }}">{{ $it['action'] ?? 'افتح' }} ←</a>
        </li>
    @empty
        <li class="se-calm">لا شيءَ يستدعي تدخّلك الآن — لا نتيجةَ أمنٍ حرجة، ولا مكوّنَ نظامٍ ساقطاً، ولا عطلاً حرجاً مفتوحاً، ولا سلسلةَ تدقيقٍ مكسورة، ولا نقصَ جودةٍ حرجاً، ولا هدفاً حرجاً متأخّراً.
            <small>وغيابُ الإشارة ليس شهادةَ سلامة: بطاقةٌ تقول «—» أعلاه تعني قياساً لم يبدأ.</small></li>
    @endforelse
    </ol>
    <p class="se-foot">إشاراتُ النظام كلُّها، والحرجُ وحدَه من إشارات العمل. وما دون ذلك والإقرارُ والتأجيلُ في <a href="{{ route('recs') }}">مركز التوصيات</a>.</p>
</section>

'''+s[c:].replace('<div class="card" style="margin-top:12px">\n    <h3 class="cardtitle">من أين يأتي كلُّ رقمٍ هنا؟</h3>\n    <div class="sub" style="line-height:2">','<details class="ax-hid"><summary>من أين يأتي كلُّ رقمٍ هنا؟</summary>\n    <div class="sub">').replace('    </div>\n</div>\n@endsection','    </div>\n</details>\n@endsection')
w('control/index.blade.php',s)
# ═ personalize ═
s=open('personalize.blade.php').read()
s=s.replace('''            النظام على ذوقك أنت: شاشة بدايتك، قائمتك، لوحتك — تخصيصك يخصك وحدك ولا يغيّر شيئاً لزملائك.
            <b>الإخفاء تنظيمٌ للعرض لا صلاحية</b> — ما تخفيه يبقى متاحاً بالرابط المباشر والبحث.''','''            يخصك وحدك ولا يغيّر شيئاً لزملائك. <b>الإخفاء تنظيمٌ للعرض لا صلاحية</b>: ما تخفيه يبقى متاحاً بالرابط المباشر والبحث.''')
s=s.replace('''<form method="POST" action="{{ route('prefs.update') }}">''','''<form method="POST" action="{{ route('prefs.update') }}" class="pf-ps">''')
a=s.index('    <div class="card">\n        <h3>🏁');b=s.index('        <label class="vh" for="pf-home">');s=s[:a]+'    <section class="pf-home"><h3>شاشة البداية <small>أين تهبط بعد تسجيل الدخول؟</small></h3>\n'+s[b:]
s=s.replace(' style="max-width:340px"','').replace('''        </select>
    </div>''','''        </select>
    </section>''',1)
a=s.index('    <div class="card" style="margin-top:12px">\n        <h3>🧭')
s=s[:a]+r'''    <section><h3>نمط القائمة الجانبية <small>لا يمسّ صلاحياتك، وكل رابط يبقى يعمل</small></h3>
        <div class="pf-nav">
            <label><input type="radio" name="nav_style" value="spaces" @checked($navStyle !== 'classic')>
                <span><i class="sp" aria-hidden="true"><s></s><s></s><s></s><s></s></i><b>مساحات العمل</b><small>قائمة مختصرة بالمجالات، ولكل مجالٍ صفحتُه المركزية</small></span></label>
            <label><input type="radio" name="nav_style" value="classic" @checked($navStyle === 'classic')>
                <span><i class="cl" aria-hidden="true"><s></s><s></s><s></s><s></s><s></s><s></s><s></s><s></s></i><b>القائمة الكاملة</b><small>كل الوحدات مجموعةً في القائمة كما اعتدت</small></span></label>
        </div></section>

    <section><h3>روابط القائمة العلوية <small>اضغط الرابط لتخفيه من قائمتك</small></h3>
        <div class="pf-ch">
            @foreach ($top as $l)<label><input type="checkbox" name="hidden_top[]" value="{{ $l['key'] }}" aria-label="إخفاء {{ $l['label'] }}" @checked(in_array($l['key'], $hiddenTop, true))><span>{{ $l['label'] }}</span></label>@endforeach
        </div></section>

    <section><h3>بطاقات لوحة التحكم <small>اضغط البطاقة لتخفيها، وتعود متى شئت</small></h3>
        <div class="pf-ch board">
            @foreach ($cards as $ck => $cl)<label><input type="checkbox" name="dash_hidden[]" value="{{ $ck }}" aria-label="إخفاء {{ $cl }}" @checked(in_array($ck, $dashHidden, true))><span>{{ $cl }}</span></label>@endforeach
        </div></section>

    <section><h3>كتم الإشعارات <small>ما تكتمه لا يصلك أصلاً. الموافقات والإسناد والرسائل تبقى دائماً</small></h3>
        @php $muted = (array) hub_pref('mute', []); @endphp
        <div class="pf-ch bell">
            @foreach (\App\Models\HubNotification::MUTEABLE as $mk => $ml)<label><input type="checkbox" name="mute[]" value="{{ $mk }}" aria-label="كتم {{ $ml }}" @checked(in_array($mk, $muted, true))><span>{{ $ml }}</span></label>@endforeach
        </div></section>

    <section class="pf-gr"><h3>مجموعات الوحدات <small>رتّبها بالأرقام (الأصغر أولاً)، وأخفِ ما لا يلزمك، وسمِّ الوحدات بلغتك: «العملاء» تصير «الزبائن»</small></h3>
        @foreach ($groups as $gi => $g)
            <details {{ $gi === 0 ? 'open' : '' }}>
                <summary><i aria-hidden="true">{{ $g['icon'] }}</i><b>{{ $g['g'] }}</b><small>{{ count($g['items']) }} وحدة</small></summary>
                <label class="pf-ord" for="ord-{{ $gi }}">ترتيب المجموعة
                    <input class="inp ltr" id="ord-{{ $gi }}" type="number" name="order[{{ $g['g'] }}]" min="0" max="99"
                           value="{{ ($oi = array_search($g['g'], $order, true)) === false ? '' : $oi }}" placeholder="—"></label>
                <ul>
                    @foreach ($g['items'] as $it)
                        <li><label class="pf-hide"><input type="checkbox" name="hidden[]" value="{{ $it['key'] }}" aria-label="إخفاء {{ $it['label'] }}" @checked(in_array($it['key'], $hidden, true))><span>{{ $it['label'] }}</span></label>
                            <label class="vh" for="nm-{{ $it['key'] }}">تسمية بديلة لـ{{ $it['label'] }}</label>
                            <input class="inp" id="nm-{{ $it['key'] }}" name="names[{{ $it['key'] }}]" maxlength="40"
                                   value="{{ $names[$it['key']] ?? '' }}" placeholder="تسمية بديلة"></li>
                    @endforeach
                </ul>
            </details>
        @endforeach</section>

    <div class="formfoot"><button class="btn p">حفظ التخصيص</button></div>
</form>
@endsection
'''
w('personalize.blade.php',s)
# ═ profile ═
s=open('profile.blade.php').read()
def between(x,y): 
    i=s.index(x); return s[i:s.index(y,i)]
notify=s; 
two=between("        @if ($u->totp_enabled)\n","    </div>\n\n</div>\n@endsection").replace(' style="margin-top:8px"','').replace(' style="margin-top:10px"','')
two=re.sub(r' style="[^"]*"','',two).replace('<div class="mono ltr">{{ $pending2fa }}</div>','<div class="mono ltr pf-code">{{ $pending2fa }}</div>').replace('✅ مفعّلة','مفعّلة').replace('class="crow"','class="pf-row"')
tok=between("        @if (session('newtoken'))","    </div>\n    @endunless")
nt=r'''        @if (session('newtoken'))
            <div class="pf-new"><b>مفتاحك الجديد — انسخه الآن، لن يظهر مرة أخرى:</b><div class="mono ltr">{{ session('newtoken') }}</div></div>
        @endif
        <ul class="se-mini">
            @forelse ($tokens as $t)
                <li><b>{{ $t->name }}</b>
                    <span>أُنشئ {{ $t->created_at->diffForHumans() }}{{ $t->expires_at ? ' · ينتهي ' . $t->expires_at->format('Y-m-d') : '' }}{{ $t->last_used_at ? ' · آخر استخدام ' . $t->last_used_at->diffForHumans() : ' · لم يُستخدم' }}</span>
                    @if ($t->scopes)<span>نطاقات: <bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($t->scopes, 45) }}</bdi></span>@endif
                    @if ($t->allowed_ips)<span>IP: <bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($t->allowed_ips, 45) }}</bdi></span>@endif
                    <div class="se-act">
                        <form method="POST" action="{{ route('profile.token.rotate', $t->id) }}" data-confirm="تدوير المفتاح؟ القيمة القديمة ستتوقف فوراً وتحصل على قيمة جديدة بنفس النطاقات.">
                            @csrf<button class="btn ghost xs">🔄 تدوير</button>
                        </form>
                        <form method="POST" action="{{ route('profile.token.revoke', $t->id) }}" data-confirm="إبطال المفتاح؟ التطبيقات المستخدمة له ستتوقف.">
                            @csrf @method('DELETE')<button class="btn ghost xs dn">إبطال</button>
                        </form></div></li>
            @empty
                <li class="se-calm">لا مفاتيح — أنشئ واحداً لربط أنظمة خارجية (n8n، تطبيقاتك…)</li>
            @endforelse
        </ul>
        <details class="pf-mk" @if ($errors->has('tname') || $errors->has('tscopes')) open @endif><summary class="btn sm">＋ مفتاح جديد</summary>
        <form method="POST" action="{{ route('profile.token.store') }}" class="pf-f">
            @csrf
            <label><span>اسم المفتاح <b class="req">*</b></span><input class="inp" name="tname" placeholder="مثال: n8n" required maxlength="110">@error('tname')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>أيام الصلاحية (اختياري)</span><input class="inp ltr" type="number" name="tdays" min="1" max="730"></label>
            <label><span>نطاقات (فارغ = كامل)</span><input class="inp ltr" name="tscopes" placeholder="tickets:va, projects:v" maxlength="1900" dir="ltr">@error('tscopes')<span class="ferr">{{ $message }}</span>@enderror
                <small><bdi class="mono ltr">وحدة:عمليات</bdi> والعمليات <bdi class="mono ltr">v</bdi> عرض، <bdi class="mono ltr">a</bdi> إضافة، <bdi class="mono ltr">e</bdi> تعديل، <bdi class="mono ltr">d</bdi> حذف. ولا يتجاوز صلاحيات حسابك أبداً.</small></label>
            <label><span>عناوين IP مسموحة (اختياري)</span><input class="inp ltr" name="tips" placeholder="1.2.3.4, 10.0.0.0/8" maxlength="390" dir="ltr"></label>
            <button class="btn p" type="submit">＋ إنشاء مفتاح</button>
        </form></details>
        <p class="se-foot">الاستخدام: ترويسة <bdi class="mono ltr">Authorization: Bearer &lt;المفتاح&gt;</bdi>، والتوثيق في <bdi class="mono ltr">docs/API.md</bdi></p>
'''
def pwform():
    return r'''<form method="POST" action="{{ route('profile.password') }}" class="pf-f">
            @csrf @method('PUT')
            <label><span>كلمة المرور الحالية <b class="req">*</b></span><input class="inp ltr @error('current') err @enderror" type="password" name="current" autocomplete="current-password" required>@error('current')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>كلمة المرور الجديدة <b class="req">*</b></span><input class="inp ltr @error('password') err @enderror" type="password" name="password" autocomplete="new-password" required>@error('password')<span class="ferr">{{ $message }}</span>@enderror
                <small>{{ (int) setting('auth.pw_min', 10) }} خانات على الأقل، بأحرف كبيرة وصغيرة وأرقام</small></label>
            <label><span>تأكيد كلمة المرور الجديدة <b class="req">*</b></span><input class="inp ltr" type="password" name="password_confirmation" autocomplete="new-password" required></label>
            <button class="btn p" type="submit">تغيير كلمة المرور</button>
        </form>'''
def idform(note):
    return r'''<form method="POST" action="{{ route('profile.update') }}" class="pf-f">
            @csrf @method('PUT')
            <label><span>الاسم <b class="req">*</b></span><input class="inp @error('name') err @enderror" name="name" value="{{ old('name', $u->name) }}" required maxlength="160">@error('name')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>المسمى الوظيفي</span><input class="inp @error('job_title') err @enderror" name="job_title" value="{{ old('job_title', $u->job_title) }}" maxlength="160">@error('job_title')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>الهاتف</span><input class="inp ltr @error('phone') err @enderror" name="phone" value="{{ old('phone', $u->phone) }}" maxlength="40">@error('phone')<span class="ferr">{{ $message }}</span>@enderror</label>
            <label><span>البريد الإلكتروني</span><input class="inp ltr" value="{{ $u->email }}" disabled><small>'''+note+r'''</small></label>
            <button class="btn p" type="submit">حفظ البيانات</button>
        </form>'''
w('profile.blade.php',r'''
@extends('layouts.app')
@section('title', 'ملفي الشخصي')
@section('content')
<div class="pf">
    {{-- بطاقتي: هويةٌ وحالُ أمانٍ في نظرة، والأبوابُ منها --}}
    <aside class="pf-me lead">
        <span class="pf-av" aria-hidden="true">{{ mb_substr($u->name, 0, 1) }}</span>
        <h2>{{ $u->name }}</h2>
        <p>{{ $u->job_title ?: ($u->role?->name ?? 'بلا دور') }}</p>
        <dl>
            <div><dt>الدور</dt><dd>{{ $u->role?->name ?? 'بلا دور' }}</dd></div>
            <div><dt>التحقق بخطوتين</dt><dd class="{{ $u->totp_enabled ? 'ok' : 'wn' }}">{{ $u->totp_enabled ? 'مفعّل' : 'غير مفعّل' }}</dd></div>
            @if ($u->last_login_at)<div><dt>آخر دخول</dt><dd><bdi class="mono ltr">{{ $u->last_login_at->format('Y-m-d H:i') }}</bdi></dd></div>@endif
        </dl>
        <a class="btn" href="{{ route('mysec.index') }}">🔐 جلساتي وأجهزتي</a>
        @if (\Illuminate\Support\Facades\Route::has('prefs.edit') && ! hub_is_client($u))<a class="btn ghost" href="{{ route('prefs.edit') }}">🎛️ التخصيص</a>@endif
    </aside>
    <div class="pf-body">
    <section><h3>بياناتي</h3>
        '''+idform('يتغيّر من إدارة المستخدمين فقط')+r'''
    </section>

    <section><h3>المصادقة الثنائية (2FA)</h3>
'''+two+r'''    </section>

    <section><h3>كلمة المرور</h3>
        '''+pwform()+r'''
    </section>

    <section><h3>أين تصلك التنبيهات</h3>
        @php $nprefs = is_array($u->notify_prefs) ? $u->notify_prefs : []; @endphp
        <form method="POST" action="{{ route('profile.notify') }}" class="pf-f">
            @csrf @method('PUT')
            <label><span>معرف محادثتك في تلجرام</span><input class="inp ltr @error('tg') err @enderror" name="tg" value="{{ old('tg', $nprefs['tg'] ?? '') }}" placeholder="123456789" dir="ltr">@error('tg')<span class="ferr">{{ $message }}</span>@enderror
                <small>طريقة استخراجه في مركز المراسلة (للمالك) أو من مديرك</small></label>
            <label><span>بريدٌ بديل للتنبيهات</span><input class="inp ltr @error('email') err @enderror" name="email" value="{{ old('email', $nprefs['email'] ?? '') }}" placeholder="me@example.com" dir="ltr">@error('email')<span class="ferr">{{ $message }}</span>@enderror
                <small>فارغان = القناة العامة الافتراضية</small></label>
            <button class="btn p" type="submit">حفظ الوجهات</button>
        </form>
    </section>

    {{-- (الجولة 1 · F23) حسابُ العميل لا يسكّ مفاتيحَ API: القسمُ كلُّه يُحجب عنه —
         والخادمُ يصدّ المساراتِ نفسَها (PortalGuard + المتحكّم)، فالإخفاءُ صدقُ عرضٍ لا حماية --}}
    @unless (hub_is_client($u))
    <section><h3>مفاتيح API</h3>
'''+nt+r'''    </section>
    @endunless
    </div>
</div>
@endsection
''')
s=open('profile/portal.blade.php').read()
top=s[:s.index('<div class="hero">')]
two=s[s.index("    @if ($u->totp_enabled)\n"):s.index("</div>\n\n{{-- جلساتي")]
two=re.sub(r' style="[^"]*"','',two).replace('<div>\n                <input','<div class="pf-row">\n                <input').replace('<div class="mono ltr">{{ $pending2fa }}</div>','<div class="mono ltr pf-code">{{ $pending2fa }}</div>').replace('✅ مفعّل','مفعّل').replace('<button class="btn ghost" type="submit" data-confirm','<button class="btn ghost" type="submit" data-confirm')
w('profile/portal.blade.php',top+r'''<div class="hero">
    <div><h2>⚙️ حسابي</h2>
        <div class="sub">
            {{ $u->email }}
            @if ($u->last_login_at) · آخر دخول {{ $u->last_login_at->format('Y-m-d H:i') }} @endif
        </div></div>
    <a class="btn ghost sm" href="{{ route('portal.home') }}">← مساحتي</a>
</div>

<div class="pf-body">
<section><h3>بياناتي</h3>
        '''+idform('لتغيير بريدك راسِل فريقَنا من «المحادثات».')+r'''
</section>

<section><h3>التحقق بخطوتين</h3>
'''+two+r'''</section>

<section><h3>كلمة المرور</h3>
        '''+pwform()+r'''
    <p class="se-foot">تغييرُ كلمةِ المرور يُنهي جلساتِك على الأجهزة الأخرى تلقائياً.</p>
</section>

{{-- جلساتي: حقُّ صاحبِ الحساب أن يرى أين حسابُه مفتوحٌ ويُنهي ما لا يعرفه —
     على سكّةِ `Sessions` الواحدة، وعلى صفوفه هو حصراً. --}}
<section class="pf-all"><h3>جلساتي وأجهزتي</h3>
    <ul class="se-shelf big">
    @forelse ($sessions as $s)
        <li class="{{ $s->revoked ? 'off' : '' }} {{ $s->mine ? 'me' : '' }}">
            @include('security.parts.dev', ['ua' => $s->device, 'st' => $s->revoked ? 'off' : (($s->live || $s->mine) ? 'live' : 'idle')])
            <b>{{ $s->device ?: 'جهازٌ غير معروف' }}</b>
            <span class="se-st">{{ $s->mine ? 'هذه الجلسة' : ($s->live ? 'نشطة' : ($s->revoked ? 'منتهية' : 'خاملة')) }}</span>
            <p><bdi class="mono ltr">{{ $s->ip ?: '—' }}</bdi>@if ($s->last_seen_at)<br><bdi class="mono ltr">{{ \Illuminate\Support\Str::of((string) $s->last_seen_at)->substr(0, 16) }}</bdi>@endif</p>
            @unless ($s->mine || $s->revoked)
                <form method="POST" action="{{ route('portal.session.revoke', $s->id) }}">
                    @csrf<button class="btn ghost xs dn" type="submit" data-confirm="إنهاء هذه الجلسة؟">إنهاء</button>
                </form>
            @endunless
        </li>
    @empty
        <li class="se-calm">لا جلساتٍ مسجَّلةً بعد.</li>
    @endforelse
    </ul>
    <form method="POST" action="{{ route('portal.sessions.others') }}">
        @csrf<button class="btn ghost" type="submit" data-confirm="إنهاء جلساتك على كل الأجهزة الأخرى؟">🔌 إنهاء بقيّة الجلسات</button>
    </form>
</section>
</div>

@endsection
''')
