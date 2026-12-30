{{-- (WP-4.6 · §42.9 · §42.10) تفصيلُ حدثٍ أمنيّ واحد من السجلّ المشتقّ — بمفتاح
     المصدر+المعرّف. لغير المالك تصل البياناتُ مطموسةً من المتحكّم (critic #9)،
     ولا يظهر هنا اعتمادٌ ولا before/after أبداً. --}}
@extends('layouts.app')
@section('title', 'تفصيل حدث أمني')
@section('content')
@php
    $sevLabel = ['info' => 'معلومة', 'notice' => 'ملحوظ', 'warning' => 'تحذير', 'high' => 'خطِر'][$e['severity']] ?? $e['severity'];
    $modDef = $e['module'] ? (hub_mod($e['module']) ?? null) : null;
@endphp
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span>@include('security.parts.root_crumb')<span aria-hidden="true">‹</span>@if (hub_is_owner())<a href="{{ route('security.index') }}#secevents">السجل الأمني</a>@else<span>السجل الأمني</span>@endif<span aria-hidden="true">‹</span><b><bdi class="mono ltr">{{ $e['source'] }}#{{ $e['id'] }}</bdi></b></nav>
        <h2>🧾 {{ $e['label'] }} <span class="bdg {{ $e['tone'] }}">{{ $sevLabel }}</span></h2>
        <div class="sub">
            <bdi class="mono ltr">{{ $e['code'] }}</bdi>
            · المصدر: {{ $e['source'] === 'audit' ? 'سلسلة التدقيق المختومة' : 'رادار المنع' }}
            · وقع {{ \Illuminate\Support\Carbon::parse($e['at'])->diffForHumans() }}
        </div>
    </div>
    @if ($createUrl)
        <a class="btn p" href="{{ $createUrl }}" title="نموذجُ إنشاء حادثة معبّأً بأدلّة هذا الحدث — الحفظُ عندك">🚨 افتح حادثة</a>
    @endif
</div>

{{-- جملةُ الحدث: من ← ماذا ← من أين، ومعرّفُ الطلب يجمع أثرَ الطبقات في صفحة التتبّع --}}
<dl class="se-story">
    <div><dt>من</dt><dd><b>{{ $e['user'] ?? ($e['user_id'] ? 'مستخدم محذوف' : 'زائرٌ غير مستخدم') }}</b>
        @if ($emailMode !== 'hide' && ! empty($e['email']))<span>{{ $e['email'] }}</span>@endif</dd></div>
    <div><dt>ماذا</dt><dd><b>{{ $e['label'] }}</b>
        @if (! empty($e['name']))<span>{{ $e['name'] }}</span>@endif
        @if ($e['source'] === 'radar')<span>الطلب المرفوض <bdi class="mono ltr">{{ $e['method'] ?: '—' }} {{ $e['path'] ?: '' }}</bdi></span>@if (! empty($e['detail']))<span>سبب المنع: {{ $e['detail'] }}</span>@endif @endif
        @if ($modDef)<span>{{ $modDef['label'] ?? $e['module'] }}@if ($e['record_id'] && hub_can(auth()->user(), $e['module'], 'v')) · <a href="{{ route('m.show', [$e['module'], $e['record_id']]) }}">السجل المعنيّ ←</a>@endif</span>@endif</dd></div>
    <div><dt>من أين</dt><dd><b>@if (! $e['ip'])—@elseif ($ipMasked)‹عنوان محجوب›@else<a href="{{ route('security.ip', $e['ip']) }}"><bdi class="mono ltr">{{ $e['ip'] }}</bdi></a>@endif</b>
        @if (! empty($e['device']))<span><bdi>{{ $e['device'] }}</bdi></span>@endif</dd></div>
    <div><dt>متى</dt><dd><b>{{ \Illuminate\Support\Carbon::parse($e['at'])->diffForHumans() }}</b><span>{{ $e['at'] }}</span></dd></div>
    <div><dt>معرّف الطلب</dt><dd>@if (! empty($e['request_id']))<a href="{{ route('system.trace', $e['request_id']) }}" title="أثرُ الطلب عبر الطبقات"><bdi class="mono ltr">{{ $e['request_id'] }}</bdi></a>@else<span>— (قيدٌ أقدم من عمود المعرّف أو بلا طلب)</span>@endif</dd></div>
</dl>

<section class="se-sec"><header><h3>الحادثة المرتبطة</h3></header>
    @if ($incident)
        <p><a href="{{ route('m.show', ['incidents', $incident->id]) }}"><b>{{ $incident->title }}</b></a>
            @if ($incident->severity)<span class="bdg wn">{{ $incident->severity }}</span>@endif
            @if ($incident->status)<span class="bdg g">{{ $incident->status }}</span>@endif</p>
        <p class="se-foot">رُبطت بالمرجع الآليّ في ملاحظاتها أو بمعرّف الطلب نفسِه — التحقيقُ يتابع هناك.</p>
    @elseif ($createUrl)
        <p class="se-calm">لا حادثةَ مرتبطةً بهذا الحدث بعد — زرُّ «افتح حادثة» يفتح نموذجَ الوحدة معبّأً بالأدلّة، والحفظُ قرارُك</p>
    @else
        <p class="se-calm">لا حادثةَ مرتبطةً بهذا الحدث — وفتحُ الحوادث يتطلّب صلاحيةَ الإضافة على وحدة الحوادث</p>
    @endif
</section>

{{-- (WP-6.2) وربطُه بحادثةٍ **قائمة** غيرُ فتحِ حادثةٍ جديدة: المرجعُ مفتاحُ
     الحدث المشتقّ (المصدر#المعرّف) فلا يتكرّر الدليلُ في الخطّ الزمنيّ --}}
@include('partials.incident_link', [
    'ilKind' => 'security',
    'ilRef' => $e['source'] . '#' . $e['id'],
    'ilSummary' => 'حدث أمنيّ: ' . $e['label'] . ' (' . $e['code'] . ')'
        . (! empty($e['user']) ? ' — ' . $e['user'] : ''),
    {{-- الوحدةُ والسجلّ يُمرَّران فقط إن كانا من السجلّ فعلاً وبمعرّفٍ سليم:
         قيدٌ نظاميّ («الإعدادات») أو معرّفٌ غيرُ uuid يسقط في تحقّق المتحكّم --}}
    'ilModule' => $modDef ? $e['module'] : null,
    'ilRecord' => ($modDef && $e['record_id'] && \Illuminate\Support\Str::isUuid($e['record_id'])) ? $e['record_id'] : null,
])
@endsection
