{{-- زرُّ إيقافٍ بسببه. المتغيّرات: $scope، $id، $label --}}
<details class="wf-do"><summary class="btn ghost sm danger">⏸️ {{ $label }}</summary>
    <form method="POST" action="{{ route('ai.workforce.hold') }}">@csrf<input type="hidden" name="scope" value="{{ $scope }}">@if ($id)<input type="hidden" name="{{ $scope }}" value="{{ $id }}">@endif
        <input class="inp" name="why" required maxlength="300" aria-label="سبب الإيقاف" placeholder="سبب الإيقاف"><button class="btn sm danger">أوقف الآن</button></form></details>
