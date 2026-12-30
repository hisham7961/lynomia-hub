{{-- الطرفان بمقياسٍ واحد: ما كان يُنتظر، وما رُئي. $c من `CaseDesk` --}}
@if ($c['state'] === 'settled' && $c['expected_text'] === null && $c['observed_text'] === null)<p class="sub">لم يبقَ من هذا اليوم طلب بلا مقابل.</p>@else
<dl class="sl-two">
    <div class="current"><dt>{{ $c['sides'][0] }}</dt><dd>@if ($c['expected_text'] === null)<span class="nil">لا يُعرف</span>@else<span aria-hidden="true"><i style="--w:{{ $c['bars']['expected'] }}%"></i></span><bdi>{{ $c['expected_text'] }}</bdi>@endif</dd></div>
    <div><dt>{{ $c['sides'][1] }}</dt><dd>@if ($c['observed_text'] === null)<span class="nil">لا شيء بعد</span>@else<span aria-hidden="true"><i style="--w:{{ $c['bars']['observed'] }}%"></i></span><bdi>{{ $c['observed_text'] }}</bdi>@endif</dd></div>
</dl>
@endif
