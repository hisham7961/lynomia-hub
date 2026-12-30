{{-- أزرارُ الحسم — نسخةٌ واحدةٌ تستعملها العمليّةُ المحميّةُ وطلبُ العمل معاً.
     `seen_digest` بصمةُ ما عُرض هنا: صفحةُ الطلب تمرّر بصمةَ ما عرضته كلِّه، وغيرُها بصمةَ المحتوى.
     وفي السلسلة المتتابعة: الأزرارُ لصاحب الدور، ولمالك النظام بدلاً منه بعد أن يُقال له لمن هو --}}
@php
    $apSeen = $digest ?? \App\Support\Platform\Approvals\ApprovalContent::sent(\App\Support\Platform\Approvals\ApprovalContent::digest($row));
    $apMe   = auth()->user();
    $apCh   = $chain ?? \App\Support\Platform\Approvals\ApprovalChain::sheet($row);
    $apNo   = \App\Support\Platform\TwoPeople::oneOf($apMe, $row) ?? ($apCh ? \App\Support\Platform\Approvals\ApprovalChain::refusal($row, $apMe, 'approve', $apCh['step']) : null);
    $apStop = $apCh ? \App\Support\Platform\Approvals\ApprovalChain::refusal($row, $apMe, 'reject') : null;
    $apFor  = $apCh && ! $apNo && $apCh['turn'] !== (string) $apMe->id ? $apCh['turn_name'] : null;
    $apMid  = $apCh && $apCh['step'] < $apCh['of'];
@endphp
@if (\App\Support\Platform\TwoPeople::blocks($apMe, $row))
    <p class="sub">{{ \App\Support\Platform\TwoPeople::WHY }}.</p>
@else
@if ($apNo)<p class="sub">{{ rtrim(\App\Support\Platform\Approvals\ApprovalWords::of($apNo), '.') }}.</p>@endif
@if ($apFor)<p class="sub">الدورُ عند <b>{{ $apFor }}</b>. موافقتُك تأخذ خطوتَه وتُسجَّل استثناءً باسمك، ولا تأخذ بعدها خطوةً أخرى في هذا الطلب.</p>@endif
@unless ($apNo && $apStop)
<div class="apact">
    @unless ($apNo)
    <form method="POST" action="{{ route('approvals.approve', $row->id) }}"
          data-confirm="{{ $apMid ? 'الموافقة على هذه الخطوة؟ ينتقل الدورُ إلى ' . $apCh['steps'][$apCh['step']]['name'] . '.' : ($confirm ?? 'اعتماد الطلب؟') }}">
        @csrf<input type="hidden" name="seen" value="{{ $row->version }}"><input type="hidden" name="seen_digest" value="{{ $apSeen }}">@if ($apCh)<input type="hidden" name="seen_step" value="{{ $apCh['step'] }}">@endif
        <button class="btn p" type="submit">{{ $apFor ? '✓ وافق بدلاً منه' : ($apMid ? '✓ وافق على خطوتي' : ($verb ?? '✓ اعتماد')) }}</button>
    </form>
    @endunless
    <form method="POST" action="{{ route('approvals.reject', $row->id) }}" class="apno">
        @csrf<input type="hidden" name="seen" value="{{ $row->version }}"><input type="hidden" name="seen_digest" value="{{ $apSeen }}">
        <input class="inp" name="note" placeholder="سبب الرفض (اختياري)" aria-label="سبب الرفض">
        <button class="btn danger" type="submit">✕ رفض</button>
    </form>
</div>
@endunless
@endif
