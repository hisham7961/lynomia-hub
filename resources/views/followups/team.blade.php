@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'متابعات فريقي')
@section('content')
<div class="hero">
    <div>
        <h2>👥 متابعات فريقي <span class="bdg i">🤖 مساعد Hub</span></h2>
        <div class="sub">{{ FieldMask::hidden('updates', ['doing', 'next', 'workDate']) ? '' : 'الأقدمُ تأخّراً أولاً. ' }}«المُصعَّد» لم يُردّ عليه بعد سؤالين.</div>
    </div>
    <a class="btn ghost sm" href="{{ route('followups.mine') }}">🔁 متابعاتي</a>
</div>

@if ($accuracy['disabled'])
    <div class="pe-say"><span class="bdg bad">الاستخراجُ موقوفٌ آلياً</span>
        <span class="sub">{{ $accuracy['wrong'] }} من {{ $accuracy['answered'] }} ردّاً قالت «لم يكن التزاماً» — لن تُستخرج التزاماتٌ جديدة حتى تتحسّن الدقّة.</span></div>
@endif

{{-- الالتزامُ نصُّ تقريرٍ ويومُه: ما حُجب عن القارئ من التقرير محجوبٌ هنا، والموعدُ يُشتقّ منهما --}}
@php
    $noText = FieldMask::hidden('updates', ['doing', 'next']);
    $noDay = FieldMask::hidden('updates', 'workDate');
    $noDue = $noText || $noDay || $rows->contains(fn ($c) => $c->source_module !== 'updates' && \App\Support\Ai\FollowUp\CommitmentsElsewhere::where(auth()->user(), $c)['url'] === null);
    $veil = [$noText, $noDay];
@endphp
<div class="pe-chase">
        @forelse ($rows->sortBy(fn ($c) => $noDue ? (string) $c->id : (string) $c->due_on) as $c)
            @php $here = $c->source_module === 'updates'; $at = \App\Support\Ai\FollowUp\CommitmentsElsewhere::where(auth()->user(), $c);
                // محضرٌ أو تعليقٌ لا يراه المديرُ في سجلّه: يعرف أنّ لموظّفه التزاماً، لا ما فيه
                [$noText, $noDay, $noDue] = $here ? [$veil[0], $veil[1], $veil[0] || $veil[1]] : array_fill(0, 3, $at['url'] === null);
                $dl = $c->due_on && ! $noDue ? (int) today()->diffInDays($c->due_on, false) : null; @endphp
            <article class="{{ $dl !== null && $dl < 0 ? 'late' : ($dl === 0 ? 'now' : '') }}"><div class="when"><b>{{ $dl === null ? '—' : abs($dl) }}</b><span>{{ $dl === null ? ($noDue ? 'الموعد محجوب عن دورك' : 'بلا موعد') : ($dl < 0 ? 'يوماً تأخّراً' : ($dl === 0 ? 'الموعدُ اليوم' : 'يوماً باقية')) }}</span></div>
                <div class="what"><b>{{ $names[$c->user_id] ?? '—' }}</b> @if (in_array((string) $c->user_id, $muted, true))<span class="bdg" title="كتم إشعاراتِ المتابعة">🔕 مكتوم</span>@endif
                    <span class="bdg {{ $c->status === 'escalated' ? 'bad' : '' }}">{{ \App\Support\Ai\FollowUp\FollowUp::STATUS_LABELS[$c->status] ?? $c->status }}</span>
                    <span class="sub">قيل في {{ $noDay ? FieldMask::TEXT : $c->said_on?->toDateString() }}، الموعد {{ $noDue ? FieldMask::TEXT : $c->due_on?->toDateString() }}@if ($c->asked_count)، سُئل {{ $c->asked_count }}@endif</span></div>
                <blockquote>{{ $noText ? 'نصُّ الالتزام محجوب عن دورك' : $c->what }} @if ($at['url'])<a href="{{ $at['url'] }}">{{ $at['link'] }}</a>@endif</blockquote>
                <div class="acts2">
                    @foreach (['done' => '✓ أُنجز', 'dropped' => '✗ أُلغي'] as $st => $label)
                        <form method="POST" action="{{ route('followups.close', $c->id) }}" class="inline">@csrf
                            <input type="hidden" name="status" value="{{ $st }}"><button class="btn ghost sm">{{ $label }}</button>
                        </form>
                    @endforeach
                </div>
            </article>
        @empty
            <div>@include('partials.empty', ['text' => 'لا التزاماتٍ مفتوحة في فريقك.', 'icon' => '👥'])</div>
        @endforelse
</div>
@endsection
