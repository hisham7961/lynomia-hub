{{-- إيقافٌ قائم: ماذا ولماذا ومن، وما ينتظر خلفه قبل أن يُرفع. المتغيّرات: $stop --}}
@php
    use App\Support\Connect\Said;
    use App\Support\Connect\Shown\Clock;
@endphp
<div class="wf-stop" role="status"><p><b>القراءة موقوفة: {{ $stop['what'] }}@if ($stop['company']) في {{ $stop['company'] }}@endif.</b> {{ $stop['why'] }}
    <small>@if ($stop['by']){{ $stop['by'] }}، @endif منذ {{ Clock::at($stop['since']) }}@if ($stop['until'])، حتى {{ Clock::at($stop['until']) }}@endif</small></p>
    @if ($stop['may_lift'])<details><summary class="btn ghost sm">ارفع الإيقاف</summary>
        @if ($stop['before'])<ul class="sl-notes">@foreach ($stop['before'] as $what => $its)<li>@if ($its['look'])<b>انظر أولاً.</b> @endif{{ Said::of('before', $what) }}: {{ number_format($its['count']) }}</li>@endforeach</ul>@endif
        <form method="POST" action="{{ route('connect.stop.lift', $stop['id']) }}">@csrf<input class="inp" name="why" maxlength="300" aria-label="لماذا تستمر القراءة" placeholder="لماذا تستمر (اختياري)"><button class="btn sm">استأنف القراءة</button></form></details>@endif</div>
