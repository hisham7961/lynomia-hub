<form method="GET" action="{{ route('sourcereview.index') }}" class="sl-ask" aria-label="بحث في المربوط" role="search">
    <input type="hidden" name="tab" value="{{ $tab }}"><input type="hidden" name="company" value="{{ $company }}">
    <label>النوع <select class="inp" name="kind" data-submit-on-change>@foreach ($kinds as $k => $n)<option value="{{ $k }}" @selected($k === $kind)>{{ $n }}</option>@endforeach</select></label>
    <label>رقم أو رمز أو اسم <input class="inp" type="search" name="q" maxlength="100" value="{{ $q }}"></label>
    <button class="btn">بحث</button>
    @if ($mayJoin)<a class="btn p" href="{{ route('sourcereview.join', ['company' => $company]) }}">اربط عميلين</a>@endif
</form>
@if ($rows->isEmpty())
    @include('partials.empty', ['art' => $q === '' ? 'empty' : 'search', 'text' => $q === '' ? 'لم يُربط شيء من هذا النوع بين مصدرين بعد.' : 'لا شيء مربوطاً يحمل «' . $q . '».'])
@else
@foreach ($rows as $x)
<article class="rv-ask" aria-label="{{ $x['kind_label'] }}: {{ $x['parts'][0]['name'] ?? 'شيء واحد' }}">
    @php $hows = array_map(fn ($p) => $p['rule_label'] . ($p['by'] ? '، ' . $p['by'] : '') . '، منذ ' . $p['since']->format('Y-m-d'), $x['parts']); $isOne = count(array_unique($hows)) === 1; @endphp
    <div class="rv-parts">@foreach ($x['parts'] as $i => $p)<div>@include('sourcereview._part')@if (! $isOne)<small>{{ $hows[$i] }}</small>@endif</div>@endforeach</div>
    @if ($isOne)<p class="sub">{{ $hows[0] }}</p>@endif
    @if ($x['more'] > 0)<p class="sub">ومعها أجزاء أخرى عددها {{ $x['more'] }}.</p>@endif
    @if ($x['may_decide'])
    <details class="rv-more"><summary class="btn ghost sm">افصل جزءاً منه</summary>
        <form method="POST" action="{{ route('sourcereview.split') }}" class="rv-do">@csrf
            <input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="thing" value="{{ $x['id'] }}"><input type="hidden" name="seen" value="{{ $x['seen'] }}">
            <fieldset><legend>ما يُفصل يصير شيئاً وحده</legend>@foreach ($x['parts'] as $p)<label class="chk"><input type="checkbox" name="links[]" value="{{ $p['link'] }}"> {{ $p['name'] ?? $p['key'] ?? 'جزء' }}، {{ $p['where'] }}</label>@endforeach</fieldset>
            <label>السبب، ويبقى مع القرار <input class="inp" name="why" maxlength="500" required></label><button class="btn">افصل ما اخترته</button>
        </form></details>
    @endif
</article>
@endforeach
@include('partials.pagination', ['paginator' => $rows])
@endif
