@extends('layouts.app')
@section('title', 'النتائج الأمنية')
@section('content')
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span>@include('security.parts.root_crumb')<span aria-hidden="true">‹</span><b>النتائج والتوصيات</b></nav>
        <h2>🔎 النتائج الأمنية</h2>
        <div class="sub">صفٌّ واحد لكل مشكلة: منذ متى تُرصَد، ومن أقرّ بها، وكيف تُصلَح — يُغلَق تلقائياً ما زال شرطُه ولا يُحذف تاريخُه</div>
    </div>
</div>

<div class="se-kp">@include('partials.cc.kpis', ['items' => [
    ['label' => 'حرجة غير محلولة', 'value' => $kpi['critical'], 'tone' => $kpi['critical'] ? 'bad' : 'ok'],
    ['label' => 'مرتفعة غير محلولة', 'value' => $kpi['high'], 'tone' => $kpi['high'] ? 'wn' : 'ok'],
    ['label' => 'غير محلولة إجمالاً', 'value' => $kpi['unresolved'], 'tone' => $kpi['unresolved'] ? 'wn' : 'ok'],
    ['label' => 'حُلّت خلال ٣٠ يوماً', 'value' => $kpi['resolved30'], 'tone' => 'ok'],
    ['label' => 'درجة الوضعية', 'value' => $score === null ? '—' : ((int) $score) . '٪',
     'sub' => $score === null ? 'لا قياس بعد — تبدأ مع أول لقطة يومية' : 'من آخر لقطة يومية (23:40)'],
]])</div>

{{-- (WP-4.2) اتجاهُ الوضعية من اللقطة اليومية — «لا قياس» ليس صفراً --}}
<section class="se-sec">
    <header>
        <h3>اتجاه الوضعية <small>نسبة الفحوص السليمة ٪</small></h3>
        <div class="se-hd">
            @foreach ([7, 30, 90] as $sfD)
                <a class="btn xs {{ $days === $sfD ? 'p' : 'ghost' }}" @if ($days === $sfD) aria-current="true" @endif
                   href="{{ route('security.findings', array_filter(['st' => $st, 'sev' => $sev]) + ['d' => $sfD]) }}">{{ $sfD }} يوماً</a>
            @endforeach
        </div>
    </header>
    <div>
        @include('partials.cc.trend', ['series' => $series, 'unit' => '٪',
                 'empty' => 'سيبدأ القياس من الآن — اللقطةُ اليومية (23:40) تكتب أول نقطة، ولا يُرسَم صفرٌ مُختلَق'])
    </div>
</section>

<div class="se-tools">
        <h3>النتائج <small>الأحدثُ رصداً أولاً، والعنوانُ يفتح الدليل</small></h3>
        <form method="GET" class="se-flt">
            <input type="hidden" name="d" value="{{ $days }}">
            <label class="vh" for="st">تصفية بالحالة</label>
            <select class="inp" id="st" name="st" data-submit-on-change>
                <option value="">كل الحالات</option>
                @foreach (\App\Support\Security\SecurityFindings::STATUSES as $sfK => $sfL)
                    <option value="{{ $sfK }}" @selected($st === $sfK)>{{ $sfL }}</option>
                @endforeach
            </select>
            <label class="vh" for="sev">تصفية بالشدّة</label>
            <select class="inp" id="sev" name="sev" data-submit-on-change>
                <option value="">كل الشدّات</option>
                @foreach (\App\Support\Platform\Severity::LEVELS as $sfLv)
                    <option value="{{ $sfLv }}" @selected($sev === $sfLv)>{{ \App\Support\Platform\Severity::LABELS[$sfLv] }}</option>
                @endforeach
            </select>
        </form>
    </div>
    <ol class="se-fnd">
        @forelse ($rows as $sfF)
            @php $sfN = (int) ((json_decode((string) $sfF->evidence, true) ?: [])['n'] ?? 0); @endphp
            <li class="{{ \App\Support\Platform\Severity::tone($sfF->severity) }} {{ $sfF->status === 'resolved' ? 'off' : '' }}">
                <span class="se-sv">{{ \App\Support\Platform\Severity::label($sfF->severity) }}</span>
                <div><a href="{{ route('security.finding', $sfF->id) }}">{{ $sfF->title }}</a>@if ($sfN > 1) <em title="عدد مرات الرصد">×{{ $sfN }}</em>@endif
                    <p>{{ $sfF->description }}</p>
                    @if ($sfF->remediation)<p class="se-do"><b>العلاج:</b> {{ $sfF->remediation }}</p>@endif</div>
                <div class="se-act"><b>{{ \App\Support\Security\SecurityFindings::STATUSES[$sfF->status] ?? $sfF->status }}</b><small>{{ \Illuminate\Support\Carbon::parse($sfF->last_seen_at)->diffForHumans() }}</small>
                    @if (! empty($isOwner))@include('security.parts.finding_actions', ['f' => $sfF])@endif</div>
            </li>
        @empty
            <li class="se-none">@include('partials.empty', ['text' => ($st !== '' || $sev !== '') ? 'لا نتائج بهذا التصفية' : 'لا نتائج مرصودة بعد — تُكتب مع أول لقطةٍ يومية أو تسوية'])</li>
        @endforelse
    </ol>
    {{ $rows->links('partials.pagination') }}
@endsection
