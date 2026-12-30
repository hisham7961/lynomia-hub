{{-- أيُّ يومٍ يحمل البيع (`Charts\DayGrid`): كلُّ يومٍ مربّع، والأسابيعُ أعمدة. والمجهولُ مخطَّطٌ لا فارغ.
     $g · $question · $money(نص) · $cur · $open(يوم) رابطُ مستنداته أو null · $gap سببُ الأيّام المجهولة · $invoiced من الفواتير لا من الأوامر.
     المربّعاتُ للعين، ومتوسطُ كلِّ يومِ أسبوعٍ نصٌّ بجانبها، والأيّامُ كلُّها جدولٌ تحتها. --}}
<section class="sl-why" aria-labelledby="ch-days"><h3 id="ch-days">{{ $question }}</h3>
    @if ($g['best'] !== null)<p class="sub">أكثرُ ما {{ empty($invoiced) ? 'يُباع' : 'يُفوتَر' }} يومَ {{ $g['weekdays'][$g['best']]['name'] }}: <bdi dir="ltr">{{ $money($g['weekdays'][$g['best']]['average']) }}</bdi> {{ $cur }} في اليوم الواحد. متوسطٌ ممّا عُرف من الأيّام وحدَه.</p>@endif
    <div class="ch-days">
        <div class="grid" aria-hidden="true">
            @foreach ($g['weeks'] as $w)<div><small>{{ $w['month'] }}</small>
                @foreach ($w['days'] as $d)@if ($d === null)<i></i>@else
                @php $dyU = $d['value'] === null ? null : $open($d['day']); $dyT = $d['day'] . ': ' . ($d['value'] === null ? 'بلا بيانات' : $money($d['value']) . ' ' . $cur); @endphp
                @if ($dyU)<a href="{{ $dyU }}" tabindex="-1" class="dy {{ $d['look'] }} {{ 's' . $d['step'] }}" title="{{ $dyT }}"></a>@else<i class="dy {{ $d['look'] }} {{ 's' . $d['step'] }}" title="{{ $dyT }}"></i>@endif
                @endif @endforeach</div>@endforeach
        </div>
        <ol class="week" aria-label="متوسطُ كلِّ يومٍ من الأسبوع">@foreach ($g['weekdays'] as $i => $x)<li class="{{ $i === $g['best'] ? 'top' : '' }}"><b>{{ $x['name'] }}</b><span class="bar" aria-hidden="true">@if ($x['width'] !== '0')<i style="--w:{{ $x['width'] }}%"></i>@endif</span>
            @if ($x['average'] === null)<span class="nil">غيرُ معلوم</span>@else<bdi dir="ltr">{{ $money($x['average']) }}</bdi>@endif</li>@endforeach</ol>
    </div>
    <p class="ch-dkey"><span>أقلّ</span><i class="dy none"></i>@for ($s = 1; $s <= \App\Support\Reports\Charts\DayGrid::STEPS; $s++)<i class="dy over {{ 's' . $s }}"></i>@endfor<span>أكثر</span>
        <span>الفارغُ يومٌ بلا {{ empty($invoiced) ? 'بيع' : 'فواتير' }}</span>@if ($g['under'])<span><i class="dy under s3"></i> المرتجعُ فيه أكثر</span>@endif
        @if ($g['unknown'])<span><i class="dy unknown"></i> بلا بيانات{{ empty($gap) ? '' : ': ' . $gap }}</span>@endif</p>
    <details class="sl-table"><summary>الأيّام جدولاً</summary>
        <div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">اليوم</th><th scope="col">المبلغ ({{ $cur }})</th></tr></thead>
            <tbody>@foreach (array_reverse($g['weeks']) as $w)@foreach (array_reverse($w['days']) as $d)@continue($d === null)<tr><th scope="row"><bdi dir="ltr">{{ $d['day'] }}</bdi></th><td class="mono">@if ($d['value'] === null)بلا بيانات@elseif ($u = $open($d['day']))<a href="{{ $u }}"><bdi dir="ltr">{{ $money($d['value']) }}</bdi></a>@else<bdi dir="ltr">{{ $money($d['value']) }}</bdi>@endif</td></tr>@endforeach @endforeach</tbody></table></div></details>
</section>
