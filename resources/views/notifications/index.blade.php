@extends('layouts.app')
@section('title', 'مركز الإشعارات')
@section('content')
@php
    // مركزُ الأولويات: المسارُ أولاً (ماذا يُطلب منك)، ثم القائمة، ثم ما اخترتَه بسجلّه وأفعاله
    $L = \App\Support\Collaboration\NotificationInbox::LANES; $nU = auth()->user(); $once = \App\Support\Collaboration\NotificationLink::together($items);
    $glyph = ['approval' => '✋', 'approval_due' => '✋', 'approval_turn' => '✋', 'leave' => '🗓️', 'ack' => '📝', 'policy' => '📜', 'mention' => '💬', 'reply' => '↩️', 'dm' => '✉️', 'assign' => '✅', 'task' => '✅', 'ticket' => '🎫', 'followup' => '🔁', 'custody' => '📦', 'error' => '⚠️', 'sec' => '🛡️', 'security' => '🛡️', 'sla' => '⏱️', 'flow' => '🔀'];
    $laneOf = fn ($n) => \App\Support\Collaboration\NotificationInbox::lane($n);
    $here = fn (array $x) => route('notifications.index', array_filter(['p' => $lane, 'unread' => $unread ? 1 : null] + ['page' => $items->currentPage() > 1 ? $items->currentPage() : null]) + $x);
    $newAll = array_sum(array_column($counts, 'new'));
    $dayName = fn ($d) => ! $d ? 'بلا تاريخ' : ($d->isToday() ? 'اليوم' : ($d->isYesterday() ? 'أمس' : $d->format('Y-m-d')));
@endphp
<div class="tk-top">
    <h2>مركز الإشعارات</h2>
    <p>{{ $newAll ? $newAll . ' لم تُقرأ' : 'قرأتَ كلَّ شيء' }}</p>
    <div class="fx-pick" role="group" aria-label="المعروض">
        <a class="{{ $unread ? '' : 'on' }}" href="{{ route('notifications.index', array_filter(['p' => $lane])) }}" @if (! $unread) aria-current="true" @endif>الكل</a>
        <a class="{{ $unread ? 'on' : '' }}" href="{{ route('notifications.index', array_filter(['p' => $lane, 'unread' => 1])) }}" @if ($unread) aria-current="true" @endif>غير المقروء</a>
    </div>
    <form method="POST" action="{{ route('notifications.readall') }}"
          hx-post="{{ route('notifications.readall') }}" hx-target="#bellbox" hx-swap="innerHTML"
          data-reload-after-request>
        @csrf<button class="btn ghost sm" type="submit">✓ تحديد الكل كمقروء</button>
    </form>
</div>

<nav class="tk-lanes" aria-label="الأولوية">
    @foreach ($L as $k => $d)
        <a class="{{ 'h-' . $d['hue'] }} {{ $lane === $k ? 'on' : '' }} {{ $counts[$k]['new'] ? '' : 'nil' }}" href="{{ $lane === $k ? route('notifications.index', array_filter(['unread' => $unread ? 1 : null])) : route('notifications.index', array_filter(['p' => $k, 'unread' => $unread ? 1 : null])) }}"
           @if ($lane === $k) aria-current="true" title="أظهر كل الأولويات" @endif>
            <b>{{ $counts[$k]['new'] }}</b><span>{{ $d['name'] }}<small>من {{ $counts[$k]['all'] }}</small></span>
        </a>
    @endforeach
</nav>

<div class="tk-inbox {{ $asked ? 'opened' : '' }}">
    <div class="tk-list">
        @php $day = null; @endphp
        @forelse ($items as $n)
            @php $dn = $dayName($n->created_at); $nl = $laneOf($n); @endphp
            @if ($dn !== $day)<h3 class="tk-day">{{ $dn }}</h3>@php $day = $dn; @endphp@endif
            {{-- 18.3 — النصُّ يستشير صلاحيةَ اليوم لا يومِ الكتابة (قناعٌ إن سُحبت رؤيةُ الوحدة) --}}
            <a class="tk-n {{ 'h-' . $L[$nl]['hue'] }} {{ $n->read ? 'read' : '' }} {{ $open && $open->id === $n->id ? 'on' : '' }}" href="{{ $here(['n' => $n->id]) }}#nt" @if ($open && $open->id === $n->id) aria-current="true" @endif>
                <i aria-hidden="true">{{ $glyph[$n->kind] ?? '🔔' }}</i>
                <span><em>{{ hub_notification_text($nU, $n, $once) }}</em><small>{{ $L[$nl]['name'] }}@if ($n->module && hub_mod($n->module)) في {{ hub_mod($n->module)['label'] }}@endif، {{ $n->created_at?->diffForHumans() }}</small></span>
                @unless ($n->read)<b><span class="vh">غير مقروء</span></b>@endunless
            </a>
        @empty
            @include('partials.empty', ['icon' => '🔔', 'text' => $unread ? 'لا إشعارات غير مقروءة 🎉' : 'لا إشعارات بعد'])
        @endforelse
        @include('partials.pagination', ['paginator' => $items])
    </div>

    @if ($open)
        @php $n = $open; $nl = $laneOf($n); $url = \App\Support\Collaboration\NotificationLink::webUrl($n); $url = str_starts_with($url, route('notifications.index')) ? null : route('notifications.go', $n->id);
            $nPend = $record && $n->module === 'approvals' && $record->isPending() && ! \App\Support\Platform\Approvals\ApprovalLife::expired($record); @endphp
        <article class="tk-open {{ 'h-' . $L[$nl]['hue'] }}" id="nt" aria-label="تفصيل الإشعار">
            <header><i aria-hidden="true">{{ $glyph[$n->kind] ?? '🔔' }}</i><span>{{ $L[$nl]['name'] }}</span><time datetime="{{ $n->created_at?->toIso8601String() }}">{{ $n->created_at?->format('Y-m-d H:i') }}</time>
                <a class="tk-back" href="{{ $here([]) }}">رجوع للقائمة</a></header>
            <{{ $url ? 'a' : 'div' }} class="tk-say" @if($url) href="{{ hub_safe_url($url) }}" @endif>{{ hub_notification_text($nU, $n, $once) }}</{{ $url ? 'a' : 'div' }}>
            @if ($record)
                <div class="tk-rec">@include('modules.faces._hero', ['module' => $n->module, 'def' => hub_mod($n->module), 'row' => $record])</div>
            @elseif ($n->module && hub_mod($n->module) && $n->record_id)
                <p class="tk-hint">السجلُّ وراء هذا الإشعار حُذف أو لم يعد ضمن ما تراه.</p>
            @endif
            @if ($nPend && hub_approver() && ! $record->mod)
                @include('partials._approval_decide', ['row' => $record, 'confirm' => 'اعتماد هذا الطلب؟'])
            @elseif ($nPend && \App\Support\Access\CompanyAuthority::approves($nU, $record))
                <p class="tk-hint">عمليةٌ محمية: افتحها لترى الفروق قبل الحسم.</p>
            @elseif ($nPend)
                <p class="tk-hint">ينتظر قرارَ معتمِد.</p>
            @elseif ($record && $n->module === 'approvals')
                <p class="tk-hint">{{ $record->isPending() ? 'انتهت مهلتُه ولم يُحسم' : ($record->closed_as ? 'أُغلق: ' . (\App\Support\Platform\Approvals\ApprovalLife::CLOSED[$record->closed_as] ?? $record->status) : 'حُسم: ' . $record->status) }}</p>
            @endif
            @if ($alert && $alert['status'] === 'resolved')
                <p class="tk-hint">زال سببُ هذا التنبيه.</p>
            @elseif ($alert && $alert['acknowledged_at'])
                <p class="tk-hint">يتابعه {{ $alert['acknowledged_by'] ?: 'حسابٌ لم يعد موجوداً' }} {{ \Illuminate\Support\Carbon::parse($alert['acknowledged_at'])->diffForHumans() }}.</p>
            @elseif ($alert && $alert['can_acknowledge'])
                <form method="POST" action="{{ route('notifications.acknowledge', $n->id) }}">@csrf
                    <p class="tk-hint">لم يُقرّ به أحدٌ بعد. إن تابعتَه لم يُصعَّد إلى من فوقك.</p>
                    <button class="btn" type="submit">أتابعه</button>
                </form>
            @endif
            @if ($url)<footer><a class="btn {{ $nPend && hub_approver() && ! $record->mod ? '' : 'p' }}" href="{{ hub_safe_url($url) }}">{{ $n->read ? 'افتح السجل' : 'افتح السجل واعتبره مقروءاً' }}</a></footer>@endif
        </article>
    @endif
</div>
@endsection
