{{-- المتابعةُ ونهايةُ اليوم والبحث. المتغيّرات: $track (Day::of)، $list، $listOf، $listRows، $found --}}
<section class="ai-form wf-day" id="day" aria-labelledby="wf-h5"><h3 id="wf-h5">{{ $track['today'] ? 'اليوم' : 'يوم ' . $track['day'] }}</h3>
    <nav class="wf-counts" aria-label="قوائم المتابعة">@foreach ($track['lists'] as $k => $l)
        @if ($l['count'])<a href="{{ route('ai.workforce', ['list' => $k] + ($track['today'] ? [] : ['day' => $track['day']])) }}#day" @if ($k === $list && ! $listOf) aria-current="true" @endif>{{ $l['label'] }} <b>{{ $l['count'] }}</b></a>
        @else<span>{{ $l['label'] }} <b>{{ $l['count'] === null ? '—' : 0 }}</b>@if ($l['why']) <small>{{ $l['why'] }}</small>@endif</span>@endif
    @endforeach</nav>
    @unless ($track['today'])<p class="tk-hint">ما كان مفتوحاً في يوم مضى لا يُحفظ. <a href="{{ route('ai.workforce') }}#day">عد إلى اليوم</a></p>@endunless
    @if ($list)<h4>{{ $track['lists'][$list]['label'] }}@if ($listOf)، {{ $listOf }}@endif</h4>@include('ai.workforce._rows', ['rows' => $listRows])@endif
    <div class="wf-find">
        <form method="GET" action="{{ route('ai.workforce') }}#day" role="search"><label>ابحث في الموظفين الرقميين وأعمالهم<input class="inp" type="search" name="q" maxlength="80" minlength="2" required value="{{ $found['q'] ?? '' }}"></label><button class="btn ghost">ابحث</button></form>
        <form method="GET" action="{{ route('ai.workforce') }}#day"><label>ما انتهى إليه يوم<input class="inp" type="date" name="day" max="{{ \App\Support\Platform\BusinessDate::today() }}" value="{{ $track['day'] }}"></label><button class="btn ghost">اعرضه</button></form>
    </div>
    @if ($found)<h4>نتائج «{{ $found['q'] }}»</h4>
        @if (! $found['people'] && ! $found['work'])<p>لا موظف رقمي ولا عمل تراه بهذا الاسم.</p>@endif
        @if ($found['people'])<ul class="wf-roles">@foreach ($found['people'] as $p)<li><a href="{{ route('ai.workforce.show', $p['id']) }}">{{ $p['name'] }}</a> {{ $p['role_label'] }}، {{ $p['company'] }}</li>@endforeach</ul>@endif
        @if ($found['work'])@include('ai.workforce._rows', ['rows' => $found['work']])@endif
        @if ($found['older'])<p class="tk-hint">بُحث في آخر {{ \App\Support\Ai\Workforce\Day::SEARCHED }} جولة وحدها.</p>@endif
    @endif
</section>
