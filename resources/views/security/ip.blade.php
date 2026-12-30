@extends('layouts.app')
@section('title', 'تفصيل عنوان')
@section('content')
@php $ipShown = $ipMasked ? '‹عنوان محجوب›' : $ip; @endphp
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span>@include('security.parts.root_crumb')<span aria-hidden="true">‹</span><a href="{{ route('security.ips') }}">ذكاء العناوين</a><span aria-hidden="true">‹</span><b>تفصيل عنوان</b></nav>
        <h2>🌐 @if ($ipMasked)<span>{{ $ipShown }}</span>@else<bdi class="mono ltr">{{ $ip }}</bdi>@endif
            @if ($row)<span class="bdg {{ $row->label['tone'] }}">{{ $row->label['label'] }}</span>@endif
        </h2>
        <div class="sub">أثرُ العنوان خلال {{ (int) round($range->days()) }} يوماً — وأوّلُ الظهور <b>تقريبيٌّ</b> من سجلّ التدقيق (لا سجلَّ أقدمَ منه)</div>
    </div>
    @if ($isOwner && ! $ipMasked)
        {{-- (WP-I.3) زرُّ الحظر يمرّ بشاشة القواعد بتعبئةٍ — لا مسارَ كتابةٍ من هنا --}}
        <a class="btn ghost sm" href="{{ route('security.blocks', ['ip' => $ip]) }}">⛔ حظر/سماح لهذا العنوان</a>
    @endif
</div>

@if (! $row && $known->isEmpty() && $trail->isEmpty() && $denials->isEmpty())
    <div class="se-sec">
        @include('partials.empty', ['text' => 'لا أثرَ لهذا العنوان — لا قيدَ تدقيقٍ ولا منعَ مسجَّلاً في المدى المحدَّد'])
    </div>
@else
    <div class="se-kp">@include('partials.cc.kpis', ['items' => [
        ['label' => 'دخول ناجح', 'value' => (int) ($row->success ?? 0)],
        ['label' => 'دخول فاشل', 'value' => (int) ($row->fails ?? 0), 'tone' => ($row->fails ?? 0) ? 'wn' : 'ok'],
        ['label' => 'أهداف الفشل', 'value' => (int) ($row->fail_targets ?? 0), 'tone' => ($row->fail_targets ?? 0) > 1 ? 'bad' : 'ok',
         'hint' => 'حساباتٌ متمايزة طُرقت بدخولٍ فاشل من هذا العنوان'],
        ['label' => 'محاولات مرفوضة', 'value' => (int) ($row->denials ?? 0), 'tone' => ($row->denials ?? 0) ? 'wn' : 'ok'],
        ['label' => 'أول ظهور (تقريبيّ)', 'value' => ! empty($row->first_seen) ? \Illuminate\Support\Carbon::parse($row->first_seen)->diffForHumans() : '—',
         'sub' => 'من أقدم قيد تدقيقٍ يحمل العنوان'],
    ]])</div>

    <div class="se-duo">
        <section class="se-sec"><header><h3>من يدخل منه <small>من ذاكرة العناوين</small></h3></header>
            <ol class="se-mini">
                @forelse ($known as $ipk)
                    <li><b>{{ $ipk->uname ?? '—' }}</b> {{ (int) $ipk->hits }} دخولاً
                        <span>@if ($emailMode !== 'hide' && $ipk->uemail)<bdi class="mono">{{ $emailMode === 'mask' ? \App\Support\Security\SecurityFindings::maskPII($ipk->uemail) : $ipk->uemail }}</bdi> · @endif أول ظهور {{ $ipk->first_seen_at ? \Illuminate\Support\Carbon::parse($ipk->first_seen_at)->diffForHumans() : '—' }} · آخر ظهور {{ $ipk->last_seen_at ? \Illuminate\Support\Carbon::parse($ipk->last_seen_at)->diffForHumans() : '—' }}</span></li>
                @empty<li class="se-calm">لا مستخدمَ معروفاً من هذا العنوان</li>@endforelse
            </ol></section>
        <section class="se-sec"><header><h3>ما رُدّ منه</h3></header>
            <ol class="se-mini">
                @forelse ($denials as $ipd)
                    <li><b>{{ $ipd->kind }}</b> <bdi class="mono ltr">{{ $ipd->method }} {{ $ipd->path }}</bdi><span>{{ \Illuminate\Support\Carbon::parse($ipd->created_at)->diffForHumans() }}</span></li>
                @empty<li class="se-calm">لا محاولاتِ وصولٍ مرفوضة من هذا العنوان</li>@endforelse
            </ol></section>
    </div>
    <section class="se-sec"><header><h3>أحدث أثره في التدقيق</h3></header>
        <ol class="se-log">
            @forelse ($trail as $ipt)
                <li><time>{{ \Illuminate\Support\Carbon::parse($ipt->created_at)->diffForHumans() }}</time><span><b>{{ $ipt->action }}</b> {{ $ipt->name ?: '—' }}</span></li>
            @empty<li class="se-calm">لا قيدَ تدقيقٍ بهذا العنوان</li>@endforelse
        </ol></section>
@endif
@endsection
