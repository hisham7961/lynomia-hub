@extends('layouts.app')
@section('title', 'متابعاتي')
@section('content')
<div class="hero">
    <div>
        <h2>🔁 متابعاتي <span class="bdg i">🤖 مساعد Hub</span></h2>
        <div class="sub">ما وعدتَ به في تقاريرك، أو أُسند إليك في محضر، أو وعدتَ به في تعليق. يُغلق وحدَه بالدليل، أو بردّك بنقرة.</div>
    </div>
    @if (\App\Support\Ai\FollowUp\FollowUp::teamUserIds(auth()->user()) !== [])
        <a class="btn ghost sm" href="{{ route('followups.team') }}">👥 متابعات فريقي</a>
    @endif
</div>

@if (! $enabled)
    <div class="pe-say"><span class="bdg wn">متوقّف</span> <span class="sub">المتابِع مطفأٌ من الإعدادات (followup.enabled).</span></div>
@endif
@if ($muted)
    <div class="pe-say"><span class="bdg">مكتوم</span> <span class="sub">كتمتَ إشعاراتِ المتابعة من تفضيلاتك — الالتزاماتُ تظهر هنا، ولا تصلك أسئلة.</span></div>
@endif

@php $reads = fn ($c) => \App\Support\Ai\FollowUp\CommitmentsElsewhere::reads(auth()->user(), $c); $veiled = 'نصُّه محجوبٌ عنك: لم يعد مصدرُه مفتوحاً لك'; @endphp
<div class="pe-chase">
@forelse ($open->sortBy(fn ($c) => (string) $c->due_on) as $c)
    @php $dl = $c->due_on ? (int) today()->diffInDays($c->due_on, false) : null; @endphp
    <article class="{{ $dl !== null && $dl < 0 ? 'late' : ($dl === 0 ? 'now' : '') }}"><div class="when"><b>{{ $dl === null ? '—' : abs($dl) }}</b><span>{{ $dl === null ? 'بلا موعد' : ($dl < 0 ? 'يوماً تأخّراً' : ($dl === 0 ? 'الموعدُ اليوم' : 'يوماً باقية')) }}</span></div>
        <div class="what">
            <b>{{ $reads($c) ? $c->what : $veiled }}</b>
            <span class="bdg {{ $c->status === 'escalated' ? 'bad' : '' }}">{{ \App\Support\Ai\FollowUp\FollowUp::STATUS_LABELS[$c->status] ?? $c->status }}</span>
            <span class="sub">{{ \App\Support\Ai\FollowUp\CommitmentsElsewhere::how($c) }} {{ $c->said_on?->toDateString() }} · الموعد {{ $c->due_on?->toDateString() }}
                @if ($c->asked_count) · سُئلتَ {{ $c->asked_count }} مرّة @endif</span>
        </div>
        @php $at = \App\Support\Ai\FollowUp\CommitmentsElsewhere::where(auth()->user(), $c); @endphp
        @if ($c->quote && $at['url'])<blockquote>«{{ $c->quote }}» — <a href="{{ $at['url'] }}">{{ $at['link'] }}</a></blockquote>@endif
        <div class="acts2">
            @foreach (['done' => '✓ أُنجز', 'working' => '⏳ ما زال جارياً', 'dropped' => '✗ أُلغي', 'wrong' => '🚫 لم يكن التزاماً'] as $a => $label)
                <form method="POST" action="{{ route('followups.answer', $c->id) }}" class="inline">@csrf
                    <input type="hidden" name="answer" value="{{ $a }}">
                    <button class="btn {{ $a === 'done' ? 'p' : 'ghost' }} sm">{{ $label }}</button>
                </form>
            @endforeach
            <form method="POST" action="{{ route('followups.answer', $c->id) }}" class="inline" style="display:flex;gap:6px;align-items:end">@csrf
                <input type="hidden" name="answer" value="postponed">
                <input class="inp" type="date" name="date" min="{{ today()->toDateString() }}" required aria-label="التاريخ الجديد">
                <button class="btn ghost sm">📅 تأجّل إلى</button>
            </form>
        </div>
    </article>
@empty
    <div>@include('partials.empty', ['text' => 'لا التزاماتٍ مفتوحة تنتظر ردّك.', 'icon' => '🔁'])</div>
@endforelse
</div>

@if ($closed->isNotEmpty())
    <div class="pe-past">
        <h3>أُغلقت مؤخّراً</h3>
        <div class="tblwrap"><table class="tbl">
            <thead><tr><th>الالتزام</th><th>الحالة</th><th>أغلقه</th><th>متى</th></tr></thead>
            <tbody>
            @foreach ($closed->take(20) as $c)
                <tr><td>{{ $reads($c) ? $c->what : $veiled }}</td><td>{{ \App\Support\Ai\FollowUp\FollowUp::STATUS_LABELS[$c->status] ?? $c->status }}</td>
                    <td>{{ ['ai' => '🤖 بالدليل', 'user' => 'أنت', 'manager' => 'مديرك'][$c->closed_by] ?? '—' }}</td>
                    <td class="sub">{{ $c->closed_at?->diffForHumans() }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </div>
@endif
@endsection
