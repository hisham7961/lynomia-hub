@extends('layouts.app')
@section('title', 'سجل Webhook')
@section('content')
<div class="hero">
    <div>
        <h2>📜 سجل المحاولات — {{ $h->name }}</h2>
        <div class="sub mono ltr">{{ $h->url }}</div>
    </div>
    <a class="btn ghost sm" href="{{ route('webhooks.index') }}">🪝 كل الاشتراكات ←</a>
</div>

<section class="tc-tries">
    @forelse ($rows as $d)
        <article class="{{ $d->state === 'sent' ? 't-ok' : ($d->state === 'failed' ? 't-bad' : 't-wn') }}">
            <b class="tc-lamp">{{ ['sent' => 'أُرسل', 'failed' => 'فشل', 'queued' => 'بالانتظار', 'sending' => 'قيد الإرسال'][$d->state] ?? $d->state }}</b>
            <div>
                <p><span class="mono ltr">{{ $d->event }}</span> <small class="mono ltr">{{ substr($d->event_id, 0, 8) }}</small></p>
                <small>{{ $d->code ? 'HTTP ' . $d->code . ($d->ms !== null ? ' · ' . $d->ms . 'ms' : '') : 'بلا رد' }} · {{ $d->tries }} محاولات@if ($d->next_at && $d->state === 'queued') · التالية {{ $d->next_at->diffForHumans() }}@endif</small>
                @if ($d->error)<p class="ferr" dir="auto">{{ \Illuminate\Support\Str::limit($d->error, 70) }}</p>@endif
                <details><summary>JSON</summary><pre class="tc-pre mono ltr">{{ \Illuminate\Support\Str::limit($d->payload, 3000) }}</pre></details>
            </div>
            <time>{{ $d->created_at->diffForHumans() }}</time>
            <form class="inline" method="POST" action="{{ route('webhooks.resend', [$h->id, $d->id]) }}">@csrf<button class="btn ghost xs">🔁 إعادة الآن</button></form>
        </article>
    @empty
        @include('partials.empty', ['icon' => '📭', 'text' => 'لا محاولات بعد — جرّب زر الاختبار أو أنشئ سجلاً في وحدة مشمولة'])
    @endforelse
</section>
{{ $rows->links('partials.pagination') }}
@endsection
