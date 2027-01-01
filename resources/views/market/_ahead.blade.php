{{-- السعرُ المتوقَّعُ وأساسُه ومداه، والردُّ عليه. يتوقع ما في `_item` و$answers و$answering --}}
@php
    use App\Support\Insights\Strategy\Market\RivalAnswers;
    $a = $r['ahead']; $said = $answers[$r['id']] ?? []; $now_ = collect($said)->first(fn ($x) => in_array($x['state'], ['chosen', 'done'], true)); $may = $answering && $mayPrice && ! $now_ ? RivalAnswers::open($r) : []; $w = $was('answer');
    $m_ = fn ($v) => \App\Support\Insights\Strategy\Market\RivalBook::money($v);
@endphp
@if ($a)<details class="sl-table" @if ($open('answer') || $open('answered') || $a['state'] === 'ok' || ($now_['due'] ?? false)) open @endif><summary>السعرُ المتوقَّع{{ $now_ ? '، والردُّ عليه' : '' }}</summary>
    @if ($a['months'])<div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">آخرَ شهر</th><th scope="col">المتوقَّع</th><th scope="col">مداه</th></tr></thead><tbody>@foreach ($a['months'] as $m)<tr><th scope="row"><bdi>{{ $m['month'] }}</bdi></th><td><bdi>{{ $m_($m['value']) }}</bdi></td><td>من <bdi>{{ $m_($m['low']) }}</bdi> إلى <bdi>{{ $m_($m['high']) }}</bdi></td></tr>@endforeach</tbody></table></div>@endif
    <p class="sub">{{ $a['said'] }} {{ $a['basis'] }}</p>
    @foreach ($said as $x)<div class="sq"><p><b>{{ $x['name'] }}</b> <span class="bdg {{ $x['due'] ? 'wn' : '' }}">{{ $x['due'] ? 'حان أن يُراجع' : $x['state_label'] }}</span></p>
        <p class="sub">{{ $x['why'] }} اختاره {{ $x['by'] }} في <bdi>{{ $x['on'] }}</bdi> والسعرُ <bdi>{{ $m_($x['was']) }}</bdi>، ويعود إليه في <bdi>{{ $x['look_on'] }}</bdi>. يُتّقى منه: {{ $x['beware'] }} ونجاحُه: {{ $x['success'] }}</p>
        @if ($x['came'])<ul class="wq-acted">@foreach ($x['came'] as $c)<li><span><bdi>{{ $c['month'] }}</bdi>: توقعنا <bdi>{{ $m_($c['said']) }}</bdi>، و{{ $c['seen'] === null ? 'لم يسجّل أحدٌ سعرَه' : 'رُئي' }} @if ($c['seen'])<bdi>{{ $m_($c['seen']) }}</bdi>@endif</span>@if ($c['within'] !== null)<small>{{ $c['within'] ? 'داخل المدى' : 'خارج المدى' }}</small>@endif</li>@endforeach</ul>@endif
        @if ($x['outcome'])<p class="sub">{{ $x['state_label'] }} في <bdi>{{ $x['closed_on'] }}</bdi>، {{ $x['closed_by'] }}: {{ $x['outcome'] }}@if ($x['state'] === 'looked') وهذا ما رُئي قبله وبعده، ولا يُثبت السبب.@endif</p>@endif
        @if ($mayPrice && in_array($x['state'], ['chosen', 'done'], true))<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="answered"><input type="hidden" name="item" value="{{ $r['id'] }}"><input type="hidden" name="reply" value="{{ $x['id'] }}">
            <label class="wide">ما رأيتَه بعده، أو لماذا يُترك<input class="inp" name="outcome" maxlength="500" value="{{ $was('answered')('outcome') }}"></label>
            @if ($x['state'] === 'chosen' && ! $x['looks'])<button class="btn" name="to" value="done">نُفّذ</button>@endif @if ($x['looks'])<button class="btn p" name="to" value="looked">راجعتُه</button>@endif<button class="btn ghost" name="to" value="dropped">اتركه</button></form>@endif</div>@endforeach
    @if ($may)<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="answer"><input type="hidden" name="item" value="{{ $r['id'] }}"><input type="hidden" name="read" value="{{ RivalAnswers::print($r) }}">
        <label>ماذا نفعل؟<select class="inp" name="answer" required><option value="">اختر</option>@foreach ($may as $k)<option value="{{ $k }}" @selected($w('answer') === $k)>{{ RivalAnswers::ALL[$k][0] }}</option>@endforeach</select></label>
        <label>متى نعود إليه؟<input class="inp mono" type="date" name="look_on" required min="{{ today()->addDay()->toDateString() }}" value="{{ $w('look_on', today()->addDays(30)->toDateString()) }}"></label>
        <label class="wide">لماذا؟<input class="inp" name="why" maxlength="500" required value="{{ $w('why') }}"></label><button class="btn p">سجّل الردّ</button></form>
        <details class="wq-more"><summary>ما في كلِّ ردّ</summary><ul class="wq-acted">@foreach ($may as $k)<li><span><b>{{ RivalAnswers::ALL[$k][0] }}.</b> {{ RivalAnswers::ALL[$k][1] }}</span><small>يُتّقى منه: {{ RivalAnswers::ALL[$k][2] }} ونجاحُه: {{ RivalAnswers::ALL[$k][3] }}</small></li>@endforeach</ul></details>@endif
</details>@endif
