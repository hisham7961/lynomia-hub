{{-- LDS · خريطةُ مسارٍ واحد: محفّزٌ ← شرطٌ ← إجراءات. يتوقّع $flow و(اختياراً) $mark = [فهرس الإجراء => ok|bad].
     «live» لمسارٍ مفعَّلٍ عمِل فعلاً خلال ٢٤ ساعة — الحركةُ خبرٌ لا زينة. --}}
@php
    $fmDef = hub_mod($flow->module);
    $fmLive = $flow->enabled && $flow->last_run_at && $flow->last_run_at->gt(now()->subDay());
    $fmAct = ['notify' => '🔔 إشعار', 'tg' => '📨 تلجرام', 'mail' => '✉️ بريد', 'task' => '✅ إنشاء مهمة', 'set' => '✏️ تعيين حقل', 'digital' => '🤖 عمل لموظف رقمي'];
    $fmOps = ['eq' => '=', 'has' => 'يحوي', 'gt' => '>', 'lt' => '<'];
@endphp
<div class="flowmap {{ $flow->enabled ? ($fmLive ? 'live' : '') : 'off' }}" role="group" aria-label="خريطة المسار {{ $flow->name }}" tabindex="0">
    <div class="fnode trg"><small>⚡ عندما</small><b>{{ \App\Support\Platform\HubEvents::label($flow->event) }}</b>@if ($flow->status_to) إلى «{{ $flow->status_to }}»@endif
        <small>{{ $fmDef['icon'] ?? '' }} {{ $fmDef['label'] ?? $flow->module }}</small></div>
    @if ($flow->cond_field)
        <div class="fwire" aria-hidden="true"><i></i></div>
        <div class="fnode cnd"><small>🔀 بشرط</small>{{ collect($fmDef['fields'] ?? [])->firstWhere('key', $flow->cond_field)['label'] ?? $flow->cond_field }} <b>{{ $fmOps[$flow->cond_op] ?? '=' }} {{ $flow->cond_value }}</b></div>
    @endif
    <div class="fwire" aria-hidden="true"><i></i></div>
    <div class="ffan">
        @foreach ((array) $flow->actions as $i => $a)
            <div class="fnode {{ $mark[$i] ?? '' }}"><b>{{ $fmAct[$a['type'] ?? ''] ?? ($a['type'] ?? '—') }}</b>
                @if (($fmTxt = \Illuminate\Support\Str::limit((string) ($a['text'] ?? $a['title'] ?? $a['value'] ?? ''), 46)) !== '')<small>{{ $fmTxt }}</small>@endif</div>
        @endforeach
    </div>
</div>
