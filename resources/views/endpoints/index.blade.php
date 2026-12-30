@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'مركز النقاط الطرفية')
@section('content')
{{-- (Work OS · الطور J · WP-J.3 · §43/§63) أسطولُ أجهزة الشركة المسجَّلة بالتسجيل
     اللاتماثليّ (عقدُ Es256). داخليٌّ حصراً (مالك/مراقب — العميلُ ٤٠٤ من الحارس
     والمتحكّم)، والترتيبُ حتميّ (hostname ثم id). الوضعيّةُ **صادقة** (C15). --}}
@php
    $epStatus = [
        'active'    => ['نشط', 'g'],
        'suspended' => ['موقوف', 'wn'],
        'locked'    => ['مقفول', 'bad'],
        'retired'   => ['مسحوب', 'wn'],
    ];
@endphp
<div class="hero">
    <div>
        <h2>🛡️ مركز النقاط الطرفية</h2>
        <div class="sub">
            أسطولُ أجهزة الشركة، ووضعيّةُ كلِّ جهازٍ كما بلّغها نظامُه فعلاً
        </div>
    </div>
    @if (hub_is_owner())
        {{-- (الطور L · WP-L.2) مركزُ التنزيل — إدارتُه للمالك وحدَه --}}
        <a class="btn sm" href="{{ route('endpoints.releases') }}">📦 مركز تنزيل الوكيل</a>
        {{-- (مسارُ التصحيح §8/§9) تكاملُ MDM — رصدٌ فقط، لا حجبَ يُزعَم --}}
        <a class="btn sm" href="{{ route('endpoints.mdm') }}">🛡️ تكامل MDM</a>
    @endif
</div>

@if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if (session('enroll_token'))
    <div class="flash wn">
        🔑 رمزُ التسجيل (يُعرَض مرةً واحدة — القاعدةُ لا تحمل إلا بصمتَه):
        <span class="mono" dir="ltr">{{ session('enroll_token') }}</span>
        <div class="sub">صالحٌ حتى {{ session('enroll_expires_at') }} — يستهلكه جهازٌ واحدٌ لا غير.</div>
        {{-- بابُ المسار الآليّ: يُسلَّم للوكيل مع الرمز — الجهازُ لا يملك جلسةً يقرأ بها الشاشة --}}
        <div class="sub">يرسله الوكيلُ إلى <span class="mono" dir="ltr">POST /api/v1/endpoint/enroll</span> مع مفتاحه العامّ وحدَه.</div>
    </div>
@endif

<ul class="tc-facts">
    <li><b>{{ $stats['total'] }}</b>أجهزة مسجَّلة</li>
    @if ($stats['active'] !== null)<li class="t-ok"><b>{{ $stats['active'] }}</b>نشطة</li>@endif
    @if ($stats['silent'] !== null)<li class="{{ $stats['silent'] ? 't-wn' : '' }}"><b>{{ $stats['silent'] }}</b>صامتة عن النبض (أكثر من {{ $intervalMin * 3 }} دقيقة)</li>@endif
    <li><b>{{ $stats['events7'] }}</b>أحداث آخر ٧ أيام</li>
</ul>

{{-- الأسطول: كلُّ جهازٍ شاشةٌ عليها حاملُه ونبضُه، وفحوصُه لمباتٌ أسفلها --}}
@if ($devices->isEmpty())
    @include('partials.empty', ['icon' => '💻', 'text' => 'لا جهازَ مسجَّلاً بعد — يُسَكّ رمزُ تسجيلٍ (مالك/مراقب + تصعيدُ هوية) ويُشغَّل الوكيلُ على الجهاز.'])
@else
    <ul class="tc-fleet">
        @foreach ($devices as $d)
            @php
                $p = is_array($d->posture) ? $d->posture : [];
                $pOk = count(array_filter($p, fn ($v) => $v === 'active'));
                $pNc = count(array_filter($p, fn ($v) => $v !== 'active' && $v !== 'inactive'));
                [$stLabel, $stTone] = $stats['active'] === null ? ['الحالة محجوبة', ''] : ($epStatus[$d->status] ?? [$d->status, 'wn']);
                $mute = in_array($d->id, $silentIds, true);
            @endphp
            <li class="{{ $stats['silent'] === null ? 't-g' : ($d->status === 'locked' ? 't-bad' : ($mute || $d->status !== 'active' || $pNc ? 't-wn' : ($d->last_heartbeat_at ? 't-ok' : 't-g'))) }}">
                <a class="scr" href="{{ route('endpoints.show', $d->id) }}">
                    <b class="ltr">{{ $d->hostname }}</b>
                    <span>{{ $holders->get($d->employee_id)?->name ?? (FieldMask::hidden('endpoints', 'employeeId') ? 'الحامل محجوب' : 'بلا حامل') }}</span>
                    <small class="ltr">{{ $d->os }}{{ $d->agent_version ? ' · agent ' . $d->agent_version : '' }}</small>
                </a>
                <p><span class="bdg {{ $stTone }}">{{ $stLabel }}</span>@if ($mute) <span class="bdg wn">صامت</span>@endif
                    <small>{{ $d->last_heartbeat_at ? 'نبضة ' . $d->last_heartbeat_at->format('Y-m-d H:i') : (FieldMask::hidden('endpoints', 'lastHeartbeatAt') ? 'النبضة محجوبة' : 'لم ينبض بعد') }}</small></p>
                {{-- «سليمة x/y» عدُّ القراءات 'active' **الصادقة** فقط — والمجهول/الممنوع يُعَدّ «غير مُهيّأ» --}}
                <p>@if ($p === [])<small>لا قراءةَ بعد</small>
                    @else<span class="pins" aria-hidden="true">@foreach ($p as $v)<i class="{{ $v === 'active' ? 't-ok' : ($v === 'inactive' ? 't-bad' : 't-g') }}"></i>@endforeach</span><small>سليمة {{ $pOk }}/{{ count($p) }}@if ($pNc > 0) · غير مُهيّأ {{ $pNc }}@endif</small>@endif</p>
            </li>
        @endforeach
    </ul>
@endif

@if (hub_is_owner() || hub_monitor())
    <section class="tc-mint">
        <div><h3>تسجيلُ جهازٍ جديد</h3>
            <p>رمزٌ لمرّةٍ واحدة بمهلة {{ max(5, (int) setting('endpoint.enroll_ttl_min', 15)) }} دقيقة، مربوطٌ بأصلٍ <b>مملوكٍ للشركة</b> — ومنه تُشتقّ الشركةُ والحاملُ والمحطّة. الجهازُ يولّد مفاتيحَه محلياً ويرسل العامَّ وحدَه.</p></div>
        <form method="post" action="{{ route('enroll.mint') }}">
            @csrf
            <label for="ep-as">الأصل</label>
            <select id="ep-as" name="assetId" class="inp" required>
                <option value="">— أصلٌ مملوكٌ للشركة —</option>
                @foreach (hub_scope(\App\Models\Asset::query(), 'assets')
                    ->whereNotNull('company_id')
                    ->where(fn ($q) => $q->whereNull('owner_scope')->orWhere('owner_scope', '!=', \App\Models\Asset::OWNER_BYOD))
                    ->whereNotIn('status', \App\Models\Asset::ENDPOINT_INELIGIBLE_STATUSES)
                    ->orderBy('name')->orderBy('id')->limit(100)->get(['id', 'code', 'name']) as $as)
                    <option value="{{ $as->id }}">{{ $as->code && ! FieldMask::hidden('assets', 'code') ? $as->code . ' — ' : '' }}{{ FieldMask::title('assets', $as) }}</option>
                @endforeach
            </select>
            <button class="btn sm">سكُّ رمزِ تسجيل</button>
            <span class="sub">يتطلب تصعيدَ هوية (step-up). الأصلُ الشخصيّ (BYOD) لا يظهر ولا يُقبَل.</span>
        </form>
    </section>
@endif
@endsection
