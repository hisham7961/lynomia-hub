{{-- من أين جاء رقمُ المؤشّر: قاعدتُه ونسختُها ومصدرُها. المتغيّرات: $rule (`KpiCentre::rule`)، $cut (للاتّجاه بدايةٌ يومَ تغيّرت القاعدة)، $restarts (ويومَ تغيّرت العملة) --}}
<details class="from">
    <summary>من أين جاء الرقم</summary>
    <p>القاعدة رقم <b>{{ $rule['version'] }}</b>{{ $rule['since'] ? '، وتسري منذ ' . $rule['since']->format('Y-m-d') : '، ولم تتغيّر منذ بُني المؤشر' }}.</p>
    <p>يُحسب من السجلات لحظة فتح الصفحة:</p>
    <ul>
        @foreach ($rule['sources'] as $x)
            <li>@if ($x['url'])<a class="lnk" href="{{ $x['url'] }}">{{ $x['reads'] }}</a>@else{{ $x['reads'] }}@endif</li>
        @endforeach
    </ul>
    @if ($cut)<p>خط الاتجاه يبدأ من اليوم الذي تغيّرت فيه القاعدة، فما قبله حُسب بغيرها.</p>@endif
    @if ($restarts)<p>خط الاتجاه يبدأ من حيث صارت اللقطات بعملة الرقم الحالي. ما قبلها بعملة أخرى أو لم تُسجَّل عملته، فلا يُطرح منه.</p>@endif
    @if ($rule['before'])
        <p>كانت قاعدته قبلها:</p>
        <ul>
            @foreach (array_slice(array_reverse($rule['before']), 0, 5) as $was)
                <li>رقم {{ $was['v'] ?? '' }}، حتى {{ substr((string) ($was['until'] ?? ''), 0, 10) }}: {{ $was['words'] ?? '' }}</li>
            @endforeach
        </ul>
    @endif
</details>
