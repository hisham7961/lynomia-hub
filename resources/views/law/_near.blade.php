{{-- ما فات موعدُه أو اقترب، من سجل الامتثال ومن الملفّ. $near من `LawDates::near` --}}
@php use App\Support\Insights\Duties\DutyJudge; @endphp
<ol class="wq-notes">@foreach ($near as $d)@php $t = DutyJudge::when($d['days']); @endphp
    <li class="{{ $d['state'] === DutyJudge::LATE ? 'late' : ($d['near'] ? 'soon' : 'lw-far') }}">@if ($t)<time datetime="{{ $d['deadline'] }}"><b class="{{ $d['days'] === 0 ? 'cb-td' : '' }}">{{ $t[0] }}</b>{{ $t[1] }}<small class="mono">{{ $d['deadline'] }}</small></time>@else<span class="cb-k">بلا موعد</span>@endif
        <div>@if ($d['url'])<a href="{{ $d['url'] }}"><bdi>{{ $d['title'] }}</bdi></a>@else<b><bdi>{{ $d['title'] }}</bdi></b>@endif<p>{{ implode('، ', array_filter([$d['kind'], $d['authority'], $d['why']])) }}</p></div></li>@endforeach</ol>
