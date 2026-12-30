@extends('layouts.app')
@section('title', 'متابعات فريقي')
@section('content')
<div class="hero">
    <div>
        <h2>👥 متابعات فريقي <span class="bdg i">🤖 مساعد Hub</span></h2>
        <div class="sub">الأقدمُ تأخّراً أولاً. «المُصعَّد» لم يُردّ عليه بعد سؤالين.</div>
    </div>
    <a class="btn ghost sm" href="{{ route('followups.mine') }}">🔁 متابعاتي</a>
</div>

@if ($accuracy['disabled'])
    <div class="pe-say"><span class="bdg bad">الاستخراجُ موقوفٌ آلياً</span>
        <span class="sub">{{ $accuracy['wrong'] }} من {{ $accuracy['answered'] }} ردّاً قالت «لم يكن التزاماً» — لن تُستخرج التزاماتٌ جديدة حتى تتحسّن الدقّة.</span></div>
@endif

<div class="pe-chase">
        @forelse ($rows->sortBy(fn ($c) => (string) $c->due_on) as $c)
            @php $dl = $c->due_on ? (int) today()->diffInDays($c->due_on, false) : null; @endphp
            <article class="{{ $dl !== null && $dl < 0 ? 'late' : ($dl === 0 ? 'now' : '') }}"><div class="when"><b>{{ $dl === null ? '—' : abs($dl) }}</b><span>{{ $dl === null ? 'بلا موعد' : ($dl < 0 ? 'يوماً تأخّراً' : ($dl === 0 ? 'الموعدُ اليوم' : 'يوماً باقية')) }}</span></div>
                <div class="what"><b>{{ $names[$c->user_id] ?? '—' }}</b> @if (in_array((string) $c->user_id, $muted, true))<span class="bdg" title="كتم إشعاراتِ المتابعة">🔕 مكتوم</span>@endif
                    <span class="bdg {{ $c->status === 'escalated' ? 'bad' : '' }}">{{ \App\Support\Ai\FollowUp\FollowUp::STATUS_LABELS[$c->status] ?? $c->status }}</span>
                    <span class="sub">قيل في {{ $c->said_on?->toDateString() }}، الموعد {{ $c->due_on?->toDateString() }}@if ($c->asked_count)، سُئل {{ $c->asked_count }}@endif</span></div>
                <blockquote>{{ $c->what }} <a href="{{ route('m.show', ['updates', $c->source_id]) }}">التقرير</a></blockquote>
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
