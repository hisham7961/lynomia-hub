{{-- جودةُ عمله من قرارات البشر، وآخرُ تجربةٍ له. المتغيّرات: $quality، $trial، $tryNo، $canTry، $d --}}
<section class="ai-form" aria-labelledby="ws-h4"><h3 id="ws-h4">جودة عمله</h3>
    @if ($quality['decided'])@if ($quality['first'] !== null)<p><b>قُبل من أول مرة {{ $quality['first'] }}٪</b></p>@else<p class="tk-hint">{{ $quality['why'] }}.</p>@endif
        <p>في {{ $quality['days'] }} يوماً: قُبل {{ $quality['accepted'] }}، وأُعيد {{ $quality['returned'] }}@if ($quality['faults']) ({{ implode('، ', array_map(fn ($f) => $f['label'] . ' ' . $f['n'], $quality['faults'])) }})@endif.
            @if ($quality['reviewed'])مراجعات مستقلة {{ $quality['reviewed'] }}، وجدت {{ $quality['reviewed_ok'] }} سليمة.@endif</p>
    @else<p class="tk-hint">لم يحسم إنسان شيئاً من عمله في {{ $quality['days'] }} يوماً.</p>@endif
    @if ($trial)<p>تجربته على التمارين: نجح {{ $trial['passed'] }} من {{ $trial['total'] }} في <span class="mono ltr">{{ substr((string) $trial['at'], 0, 10) }}</span>.@if ($trial['stale']) <span class="bdg wn">تغيّرت شروطه أو التمارين بعدها</span>@endif</p>
        @if ($trial['failed'])<ul class="wf-roles">@foreach ($trial['failed'] as $f)<li><b>{{ $f['title'] }}</b> {{ $f['saw'] }}</li>@endforeach</ul>@endif @endif
    @if ($canTry)@if ($tryNo)<p class="tk-hint">{{ $tryNo }}</p>@else<form method="POST" action="{{ route('ai.workforce.try', $d->id) }}">@csrf<button class="btn">جرّبه على التمارين</button> <small class="tk-hint">أجوبة محفوظة تمتحن ما يمنعه ويفحص مسوداته. لا تنادي نموذجاً ولا تكلّف شيئاً.</small></form>@endif @endif
</section>
