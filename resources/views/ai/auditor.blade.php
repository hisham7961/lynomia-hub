@extends('layouts.app')
@section('title', 'المدقّق — دقّتُه وحالتُه')
@section('content')

{{-- ═══ المدقّق (docs/ai-hub/46-ai-roadmap.md §٣.٥ · A4) — أعدادٌ لا محتوى ═══
     النتائجُ نفسُها في مركز الفعل مُعادةَ التنطيق لكلِّ مشاهد؛ هنا دقّةُ كلِّ كاشف: ماذا فعل
     المديرون بإشاراته فعلاً — إقرارٌ وتأجيلٌ (صحيحٌ وأتابعه) أو رفضٌ (ليس صحيحاً). --}}

<div class="tk-top"><h2>المدقّق</h2><p>يقرأ عملَ الفريق يوميّاً ويقترح ولا يكتب</p></div>

@include('ai._sections')

<p class="ad-now">المدقّق: <b>{{ $enabled ? 'يعمل' : 'مطفأ (auditor.enabled)' }}</b> <span>كواشفُ الذكاء: <b>{{ $aiWhyNot === null ? 'جاهزة' : $aiWhyNot }}</b></span> <span>الغرض: <span class="mono">{{ $profile }}</span></span> <span>سقفُ النداءات في الجولة: <b>{{ $maxCalls }}</b></span></p>

{{-- كلُّ كاشفٍ ميزان: ما أقرّه المديرون في كفّةٍ وما رفضوه في الأخرى --}}
<div class="ad-list" data-auditor-accuracy>
    @foreach ($rows as $row)
        @php $total = $row['ack'] + $row['snoozed'] + $row['dismissed']; $pc = fn ($n) => $total ? round($n * 100 / $total, 1) : 0; @endphp
        <article data-detector="{{ $row['key'] }}" class="{{ $row['disabled'] ? 'off' : '' }}">
            <div><h3>{{ $row['label'] }}</h3><small>{{ $row['source'] === 'ai' ? 'بالذكاء' : 'حسابيّ' }}، <span class="mono">{{ $row['key'] }}</span></small></div>
            <p class="ad-open"><b>{{ $row['open'] }}</b> مفتوحة <small>{{ $row['resolved'] }} زال شرطُها</small></p>
            <div class="ad-bal">
                <div aria-hidden="true">@if ($total)<i class="ok" style="--w:{{ $pc($row['ack']) }}%"></i><i class="wait" style="--w:{{ $pc($row['snoozed']) }}%"></i><i class="no" style="--w:{{ $pc($row['dismissed']) }}%"></i>@endif</div>
                <small>أقرّها المديرون {{ $row['ack'] }}، أجّلوها {{ $row['snoozed'] }}، رفضوها {{ $row['dismissed'] }}</small>
            </div>
            <p class="ad-rate">@if ($row['rate'] === null)<small>لا تصرّفَ بعد</small>
                @else<b class="{{ $row['rate'] >= $maxRate ? 'txt-bad' : '' }}">{{ (int) round($row['rate'] * 100) }}٪</b> <small>نسبةُ الرفض @if ($total < $minN)({{ $total }} من {{ $minN }} قبل الحكم)@endif</small>@endif</p>
            <div class="pv-do"><span class="bdg {{ $row['disabled'] ? 'wn' : 'ok' }}">{{ $row['disabled'] ? 'مطفأ' : 'يعمل' }}</span>
                @if ($manage)
                    <form method="post" action="{{ route('ai.auditor.toggle', $row['key']) }}">
                        @csrf
                        <button class="btn ghost sm">{{ $row['disabled'] ? 'أعِد تشغيله' : 'أطفئه' }}</button>
                    </form>
                @endif</div>
        </article>
    @endforeach
</div>
<p class="tk-hint">آخرُ {{ $window }} يوماً. وكاشفٌ يرفض المديرون <b>{{ (int) round($maxRate * 100) }}٪</b> فأكثر من إشاراته على <b>{{ $minN }}</b> تصرّفاً فأكثر يُطفأ آليّاً ويُبلَّغ المالك.</p>

@endsection
