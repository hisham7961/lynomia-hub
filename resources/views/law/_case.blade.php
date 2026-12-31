{{-- $p من `CasePage::of`، و$c القضية --}}
@php
    use App\Support\Law\SpendPaper;
    use App\Support\Platform\Counted;
    $link = fn (array $some) => new \Illuminate\Support\HtmlString(implode('، ', array_map(fn ($t, $id) => '<a href="' . e(route('m.show', ['cases', $id])) . '">' . e($t) . '</a>', $some, array_keys($some))));
@endphp
@if ($p['open'] || $p['about'] || $p['contested'])
<section class="sl-why" aria-labelledby="lw-next"><h3 id="lw-next">{{ $p['open'] ? 'ما ينتظرها' : 'ما يتعلّق بها' }}</h3>
    @if ($p['dates'])@include('law._near', ['near' => $p['dates']])
    @elseif ($p['open'] && $p['reads'])<p class="sub">القضيةُ مفتوحةٌ ولا جلسةَ ولا مهلةَ مكتوبةٌ لها.@if (hub_can(auth()->user(), 'cases', 'e')) <a href="{{ route('m.edit', ['cases', $c->id]) }}#f-stepBy">اكتب ما ينتظرها</a>@endif</p>@endif
    @if ($p['about'])<p>{{ $c->kind }} على: {{ $link($p['about']) }}</p>@endif
    @if ($p['contested'])<p>يعترض عليها: {{ $link($p['contested']) }}</p>@endif
    @if ($p['loose'])<p class="wq-nil">لم يُكتب على أيِّ قضيةٍ هذا ال{{ $c->kind }}. إن لم تكن القضيةُ الأولى في السجل فاكتب رقمَها في «موضوعها».</p>@endif</section>
@endif

<section class="sl-src" id="cost" aria-labelledby="lw-cost"><h3 id="lw-cost">ما كلّفته</h3>
@if ($p['costs'] === null)<p class="wq-nil">المبالغُ تظهر لمن يحمل «الحقول الحسّاسة» على القضايا.</p>
@else
    @php $k = $p['costs']; $post = route('law.case.cost', $c->id); $was = old('replaces'); @endphp
    @if (! $k['lines'])<p class="wq-nil">لم تُكتب لها كلفة.</p>@endif
    @foreach ($k['totals'] as $cur => $t)<p class="lw-sum"><b class="mono">{{ SpendPaper::say($t['paid'], $cur) }}</b> دُفعت@if (trim($t['owed'], '0.') !== '')، و<b class="mono">{{ SpendPaper::say($t['owed'], $cur) }}</b> مستحقّةٌ لم تُدفع بعد@endif</p>@endforeach
    @if ($k['unseen'])<p class="wq-nil">ولا يدخل في هذا {{ Counted::of($k['unseen'], 'document') }} لا يظهر لحسابك.</p>@endif
    @if ($k['lines'])<ul class="lw-l">@foreach ($k['lines'] as $l)
        <li class="lw-f"><div><b>{{ $l['kind'] }}</b><small>@foreach (array_values(array_filter([$l['day'], $l['note'], $l['by'] ? 'كتبها ' . $l['by'] : null])) as $x){{ $loop->first ? '' : '، ' }}<bdi>{{ $x }}</bdi>@endforeach</small>@if ($l['why'])<small>{{ $l['why'] }}</small>@endif</div>
            <small>@if ($l['doc'])@if ($l['doc']['url'])<a href="{{ $l['doc']['url'] }}"><bdi>{{ $l['doc']['label'] }}</bdi></a>@else<bdi>{{ $l['doc']['label'] }}</bdi>@endif @elseif ($l['state'] === 'word')<span class="bdg g">بلا مستند</span>@endif
                @if ($l['why'] === null)@if (trim($l['paid'], '0.') !== '' || $l['state'] === 'paid')<b class="mono">{{ SpendPaper::say($l['paid'], $l['currency']) }}</b> دُفعت@endif @if (trim($l['owed'], '0.') !== '')@if (trim($l['paid'], '0.') !== '')و@endif<b class="mono">{{ SpendPaper::say($l['owed'], $l['currency']) }}</b> مستحقّة@endif @endif</small>
            @if ($p['mayWrite'])<details class="wq-more" @if (old('line') === $l['id'] || $was === $l['id']) open @endif><summary>{{ $l['state'] === 'word' ? 'وصل مستندُها أو أزلها' : 'أزلها' }}</summary>
                @if ($l['state'] === 'word' && $p['documents'])<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="add"><input type="hidden" name="replaces" value="{{ $l['id'] }}"><input type="hidden" name="kind" value="{{ $l['kind'] }}"><input type="hidden" name="note" value="{{ $l['note'] }}">
                    <label>المستندُ الذي وصل<select class="inp" name="document" required><option value="">اختر</option>@foreach ($p['documents'] as $id => $d)<option value="{{ $id }}">{{ $d }}</option>@endforeach</select></label><button class="btn">ضعه مكانَها</button></form>@endif
                <form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="remove"><input type="hidden" name="line" value="{{ $l['id'] }}"><label>لماذا تُزال؟<input class="inp" name="reason" maxlength="300" value="{{ old('line') === $l['id'] ? old('reason') : '' }}" required></label><button class="btn">أزلها من الكلفة</button></form></details>@endif</li>@endforeach</ul>@endif
    @if ($p['mayWrite'])
    <div class="wq-do">
        @if ($p['documents'])<details class="wq-more" @if (old('do') === 'add' && ! $was && old('document')) open @endif><summary>اربط مستنداً ماليّاً</summary><form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="add">
            @include('law._cost_kind', ['mine' => ! (old('do') === 'add' && ! old('document'))])
            <label class="wide">المستند<select class="inp" name="document" id="f-document" required><option value="">اختر</option>@foreach ($p['documents'] as $id => $d)<option value="{{ $id }}" @selected(old('document') === (string) $id)>{{ $d }}</option>@endforeach</select></label>
            @include('law._cost_apart')<p class="wide"><button class="btn p">اربطه</button></p></form></details>@endif
        <details class="wq-more" @if (old('do') === 'add' && ! old('document')) open @endif><summary>دُفعت بلا مستند</summary><form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="add">
            @include('law._cost_kind', ['mine' => (old('do') === 'add' && ! old('document')) || ! $p['documents']])
            <label>المبلغ<input class="inp mono" name="amount" id="f-amount" inputmode="decimal" value="{{ old('amount') }}" required></label>
            <label>العملة<select class="inp" name="currency" id="f-currency" required><option value="">اختر</option>@foreach (collect(hub_mod('cases')['fields'])->firstWhere('key', 'currency')['options'] as $o)<option value="{{ $o }}" @selected(old('currency') === $o)>{{ $o }}</option>@endforeach</select></label>
            <label>يومُ الدفع<input class="inp mono" type="date" name="spent_on" id="f-spent_on" max="{{ today()->toDateString() }}" value="{{ old('spent_on') }}" required></label>
            <label class="wide">لمن دُفعت، ولماذا؟<input class="inp" name="note" id="f-note" maxlength="300" value="{{ old('note') }}"></label>
            @include('law._cost_apart')<p class="wide"><button class="btn p">اكتبها</button></p></form></details></div>
    <p class="wq-nil">ما لم يُدفع بعد يُكتب مستنداً في <a href="{{ route('m.index', 'fin') }}">المحاسبة والفواتير</a> ثم يُربط هنا، فيُقرأ مبلغُه منه.</p>
    @endif
@endif</section>
