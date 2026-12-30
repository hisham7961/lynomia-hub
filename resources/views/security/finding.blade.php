@extends('layouts.app')
@section('title', 'نتيجة أمنية')
@section('content')
@php
    $sfEv = json_decode((string) $f->evidence, true) ?: [];
    $sfStatusTone = ['open' => 'bad', 'acknowledged' => 'wn', 'resolved' => 'ok', 'ignored' => 'g'][$f->status] ?? 'g';
@endphp
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span>@include('security.parts.root_crumb')<span aria-hidden="true">‹</span><a href="{{ route('security.findings') }}">النتائج</a><span aria-hidden="true">‹</span><b><bdi class="mono ltr">{{ $f->code }}</bdi></b></nav>
        <h2>🔎 {{ $f->title }}</h2>
        <div class="sub">
            <span class="bdg {{ \App\Support\Platform\Severity::tone($f->severity) }}">{{ \App\Support\Platform\Severity::label($f->severity) }}</span>
            <span class="bdg {{ $sfStatusTone }}">{{ \App\Support\Security\SecurityFindings::STATUSES[$f->status] ?? $f->status }}</span>
            @if ($f->entity_type !== 'org')<span class="bdg g" title="نتيجةُ كيانٍ لا منظّمة">{{ $f->entity_type }}</span>@endif
        </div>
    </div>
    @if (! empty($isOwner))
        <div class="se-hd">@include('security.parts.finding_actions', ['f' => $f])</div>
    @endif
</div>

{{-- ملفُّ قضيةٍ: المشكلة ← علاجُها، ثم خطُّ عمرها، ثم الدليل --}}
<div class="se-case">
    <section><h3>لماذا تهمّ</h3><p>{{ $f->description ?: '—' }}</p></section>
    <section class="fix"><h3>العلاج</h3><p>{{ $f->remediation ?: 'لا توصيةَ مرفقة — الشرطُ يوثَّق ولا يُخترَع له علاج.' }}</p>
        @if (! empty($sfEv['url']))<a class="btn sm p" href="{{ $sfEv['url'] }}">اذهب لإصلاحه ←</a>@endif</section>
</div>
<ol class="se-life" aria-label="دورة الحياة">
    <li><b>أول رصد</b>{{ \Illuminate\Support\Carbon::parse($f->first_seen_at)->diffForHumans() }}</li>
    <li><b>آخر رصد</b>{{ \Illuminate\Support\Carbon::parse($f->last_seen_at)->diffForHumans() }}</li>
    <li class="{{ $f->acknowledged_at ? '' : 'wait' }}"><b>الإقرار</b>@if ($f->acknowledged_at){{ $ackBy ?: 'مستخدم محذوف' }} · {{ \Illuminate\Support\Carbon::parse($f->acknowledged_at)->diffForHumans() }}@else لم يُقرّ بها أحد بعد@endif</li>
    <li class="{{ $f->resolved_at ? 'ok' : 'wait' }}"><b>الحل</b>{{ $f->resolved_at ? \Illuminate\Support\Carbon::parse($f->resolved_at)->diffForHumans() : 'يُغلق حين يزول شرطُها في التسوية اليومية' }}</li>
</ol>
@if ($f->request_id)<p class="se-foot">معرّف الطلب <a href="{{ route('system.trace', $f->request_id) }}"><bdi class="mono ltr">{{ $f->request_id }}</bdi></a></p>@endif
<section class="se-sec"><header><h3>الدليل</h3></header>
    @if (! $sfEv)
        <p class="se-calm">لا دليلَ مرفقاً بهذه النتيجة</p>
    @else
        <dl class="se-ev">
            @foreach ($sfEv as $sfK => $sfV)
                <div><dt><bdi class="mono ltr">{{ $sfK }}</bdi></dt><dd>{{ is_scalar($sfV) || $sfV === null ? ($sfV ?? '—') : json_encode($sfV, JSON_UNESCAPED_UNICODE) }}</dd></div>
            @endforeach
        </dl>
    @endif
</section>
@endsection
