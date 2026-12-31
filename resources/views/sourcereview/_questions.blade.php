@php $asks = ['order' => 'أهما الطلب نفسه؟', 'product' => 'أهما الصنف نفسه؟', 'customer' => 'أهما العميل نفسه؟', 'transfer' => 'أهذه الحركة هي هذا التحويل؟']; @endphp
@if (count($kinds) > 1 && array_sum($asked) > 0)
<nav class="tabs sub" aria-label="نوع السؤال"><a class="tab {{ $kind === '' ? 'on' : '' }}" @if ($kind === '') aria-current="true" @endif href="{{ $go(['tab' => $tab]) }}">الكل</a>
    @foreach ($kinds as $k => $n)@if ($asked[$k] ?? 0)<a class="tab {{ $k === $kind ? 'on' : '' }}" @if ($k === $kind) aria-current="true" @endif href="{{ $go(['tab' => $tab, 'kind' => $k]) }}">{{ $n }} {{ $asked[$k] }}</a>@endif @endforeach</nav>
@endif
@if ($rows->isEmpty())
    @include('partials.empty', ['text' => 'لا سؤال ينتظر جواباً. ما تأكد رُبط من تلقاء نفسه، وما لا شبيه له بقي وحده.'])
@else
<p class="sl-note">لا يُربط اثنان بالظن. ما ينتظر هنا لا يدخل رقماً ولا مقارنة حتى يجيب عنه شخص، ويُرجَع عن الجواب من «ما قُرّر».{{ $may ? '' : ' يجيب هنا من يعدّل المستندات المالية بلا موافقة غيره.' }}</p>
@foreach ($rows as $x)
<article class="rv-ask" aria-labelledby="rv-{{ $x['id'] }}">
    <header><h3 id="rv-{{ $x['id'] }}">{{ $asks[$x['kind']] }}</h3><span class="bdg">{{ $x['sureness_label'] }}</span>@if ($x['worth'])<small>بقيمة <bdi>{{ $x['worth'] }}</bdi></small>@endif
        @if (in_array($x['id'], $alike, true))<label class="chk"><input type="checkbox" form="rv-many" name="many[{{ $x['id'] }}]" value="{{ $x['seen'] }}"> أجب عنه مع أمثاله</label>@endif</header>
    <div class="rv-pair {{ $x['sureness'] }}">
        <div class="rv-side">@foreach ($x['ours'] as $p)@include('sourcereview._part')@endforeach</div>
        <div class="rv-tie"><ul>
            @foreach ($x['for'] as $s)<li>{{ $s['text'] }}@if ($s['ours'] !== null && $s['ours'] !== $s['theirs'])<small><bdi>{{ $s['ours'] }}</bdi>، <bdi>{{ $s['theirs'] }}</bdi></small>@endif</li>@endforeach
            @foreach ($x['against'] as $s)<li class="no"><span class="vh">يعارضه: </span>{{ $s['text'] }}@if ($s['ours'] !== null)<small><bdi>{{ $s['ours'] }}</bdi>، <bdi>{{ $s['theirs'] }}</bdi></small>@endif</li>@endforeach</ul></div>
        <div class="rv-side">@foreach ($x['theirs'] as $p)@include('sourcereview._part')@endforeach</div>
    </div>
    @if ($x['more'] > 0)<p class="sub">ومعهما أجزاء أخرى عددها {{ $x['more'] }}.</p>@endif
    @if ($x['may_decide'])
    <form method="POST" action="{{ route('sourcereview.answer') }}" class="rv-do">@csrf
        <input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="question" value="{{ $x['id'] }}"><input type="hidden" name="seen" value="{{ $x['seen'] }}">
        <label>السبب، ويبقى مع القرار <input class="inp" name="why" maxlength="500" required></label>
        <button class="btn p" name="is" value="yes">اربطهما: هما واحد</button><button class="btn" name="is" value="no">افصلهما: هما اثنان</button>
    </form>
    @elseif ($may)<p class="sub">أحد الطرفين لا يظهر لك، فلا تجيب عنه.</p>@endif
</article>
@endforeach
@if ($alike)
<form method="POST" action="{{ route('sourcereview.answers') }}" class="rv-do rv-many" id="rv-many" aria-label="جواب واحد لما اخترته">@csrf
    <input type="hidden" name="company" value="{{ $company }}">
    <label>جواب واحد لما اخترته من الأسئلة المتشابهة. السبب <input class="inp" name="why" maxlength="500" required></label>
    <button class="btn p" name="is" value="yes">اربط كل اثنين</button><button class="btn" name="is" value="no">افصل كل اثنين</button>
</form>
@endif
@include('partials.pagination', ['paginator' => $rows])
@endif
