@extends('layouts.app')
@section('title', 'قيد تدقيق — ' . $a->action)
@section('content')
@php
    $sevTone = ['warning' => 'wn', 'high' => 'bad'][$class['severity'] ?? ''] ?? '';
    $modDef  = $a->module ? hub_mod($a->module) : null;
    $srcLbl  = ['web' => 'الويب', 'api' => 'واجهة API', 'console' => 'الطرفية', 'hook' => 'ويبهوك وارد'][$a->source ?? ''] ?? null;
@endphp

<div class="hero">
    <div style="min-width:0">
        <nav class="crumbs" aria-label="مسار التنقل">
            <a href="{{ route('audit.index') }}">سجل التدقيق</a><span aria-hidden="true">‹</span><b>قيد #{{ $a->id }}</b>
        </nav>
        <h2>🧾 {{ $a->action }}</h2>
        <div class="sub">
            <span class="bdg {{ $sevTone }}" title="الفئة والشدّة{{ ($a->severity ?? null) ? '' : ' — مشتقّة عند القراءة لقيدٍ أقدم من التطبيع' }}">{{ $categories[$class['category']] ?? $class['category'] }}</span>
            @if ($srcLbl)<span class="bdg g">{{ $srcLbl }}</span>@endif
            <span class="bdg {{ $verify['tone'] }}" title="{{ $verify['why'] }}">🔗 {{ $verify['label'] }}</span>
        </div>
    </div>
    <a class="btn ghost sm" href="{{ route('audit.index') }}">→ السجل</a>
</div>

<div class="au-ev">
{{-- الفرقُ أولاً: ما كان وما صار، جنباً إلى جنب --}}
<section class="au-main">
    <p class="au-say"><b>@if ($a->user_id){{ $actor->name ?? 'مستخدم محذوف' }}@else النظام@endif</b>
        <span class="bdg {{ $a->action === 'حذف' ? 'bad' : ($a->action === 'إضافة' ? 'ok' : '') }}">{{ $a->action }}</span>
        @if ($modDef && $a->record_id)<a href="{{ route('m.show', [$a->module, $a->record_id]) }}">{{ $aName ?: 'سجل' }}</a>@else<b>{{ $aName ?: '—' }}</b>@endif
        <small>@if ($modDef)في <a href="{{ route('m.index', $a->module) }}">{{ $modDef['label'] }}</a>@elseif ($a->module){{ $a->module }} (وحدة نظامية)@else قيدٌ نظاميّ بلا وحدة@endif</small></p>
    @if ($a->reason)<p class="au-rs">السبب: {{ \App\Support\Platform\Redactor::text(\App\Support\Platform\Audit::reason($a->module, $a->reason)) }}</p>@endif
    @if (count($diff))
        <div class="au-cmp"><div aria-hidden="true"><span></span><b>قبل</b><b>بعد</b></div>
            @foreach ($diff as $d)<dl><dt>{{ $d['label'] }}</dt><dd><span class="vh">قبل: </span><del>{{ $d['from'] }}</del></dd><dd><span class="vh">بعد: </span><ins>{{ $d['to'] }}</ins></dd></dl>@endforeach
        </div>
        <p class="se-foot">الحقول المتغيّرة وحدها. والمحجوبُ بقيود الحقل يُقال «تغيّر» ولا تُكشف قيمتاه.</p>
    @else
        <p class="se-calm">قيدٌ بلا فرق — إجراءٌ لا يحمل «قبل/بعد» (عرضٌ أو تصدير أو دخول مثلاً)</p>
    @endif

    <h3>ماذا كتب الطلبُ نفسُه أيضاً؟</h3>
    @if (! $rid)
        <p class="se-calm">قيدٌ بلا معرّف طلب — لا علاقاتٍ تُتتبَّع له</p>
    @elseif ($siblings === 0 && $relErrors->isEmpty() && $relIncidents->isEmpty() && $relTasks->isEmpty())
        <p class="se-calm">لا أثرَ آخر لهذا الطلب في التدقيق أو الأخطاء أو الحوادث</p>
    @else
        <ul class="se-mini">
            @if ($siblings > 0)
                <li><span>قيود شقيقة</span>
                    {{-- مدىً مخصّص يبدأ قبل يوم القيد — فالكبسولة الافتراضية (٧ أيام) تُخفي أشقّاءَ قيدٍ قديم --}}
                    <a href="{{ route('audit.index', ['request_id' => $rid, 'range' => 'custom',
                            'from' => \Illuminate\Support\Carbon::parse($a->created_at)->subDay()->format('Y-m-d'),
                            'to' => now()->format('Y-m-d')]) }}">{{ $siblings }} قيد تدقيقٍ آخر بنفس الطلب</a></li>
            @endif
            @foreach ($relErrors as $e)
                <li><span>خطأ</span>
                    <a href="{{ route('errors.show', $e->id) }}"><b>{{ \Illuminate\Support\Str::limit($e->message, 90) }}</b></a>
                        <span class="sub">· {{ \App\Support\Platform\IssueState::label($e->status) }}</span></li>
            @endforeach
            @foreach ($relIncidents as $i)
                <li><span>حادثة</span>
                    <a href="{{ route('m.show', ['incidents', $i->id]) }}"><b>{{ $i->title }}</b></a>
                        @if ($i->severity)<span class="bdg wn">{{ $i->severity }}</span>@endif
                        @if ($i->status)<span class="sub">· {{ $i->status }}</span>@endif</li>
            @endforeach
            @foreach ($relTasks as $t)
                <li><span>مهمة</span>
                    <a href="{{ route('m.show', ['tasks', $t->id]) }}"><b>{{ $t->title }}</b></a>
                        @if ($t->status)<span class="sub">· {{ $t->status }}</span>@endif</li>
            @endforeach
        </ul>
        <div class="sub">الأخطاءُ لمالك النظام، والحوادثُ والمهامُّ لمن يملك وحدتَيهما — كلٌّ بنطاقه.</div>
    @endif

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

{{-- (WP-6.2) اربط هذا القيدَ بحادثةٍ مفتوحة — المرجعُ رقمُ القيد، فلا يُربط مرتين --}}
@include('partials.incident_link', [
    'ilKind' => 'audit',
    'ilRef' => 'audit#' . $a->id,
    'ilSummary' => 'قيد تدقيق #' . $a->id . ': ' . $a->action
        . ($a->module ? ' — ' . ($modDef['label'] ?? $a->module) : '')
        . ($aName ? ' — ' . \Illuminate\Support\Str::limit($aName, 80) : ''),
])

@endsection
