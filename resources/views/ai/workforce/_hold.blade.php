{{-- إيقافٌ قائم: سببُه ومن وضعه، ورفعُه لمن يملكه. المتغيّرات: $h، $label --}}
<div class="wf-stop" role="status"><p><b>⏸️ {{ $label }} موقوف.</b> {{ $h['why'] }}
    <small>@if ($h['by']){{ $h['by'] }}، @endif{{ \Illuminate\Support\Carbon::parse($h['at'])->diffForHumans() }}</small></p>
    @if ($h['can_lift'])<details><summary class="btn ghost sm">ارفع الإيقاف</summary>
        <form method="POST" action="{{ route('ai.workforce.lift', $h['id']) }}">@csrf<input class="inp" name="why" required maxlength="300" aria-label="سبب رفع الإيقاف" placeholder="سبب رفع الإيقاف"><button class="btn sm">أكّد الرفع</button></form></details>@endif</div>
