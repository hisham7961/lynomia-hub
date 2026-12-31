{{-- قسمةُ أرباح المحضر وما كُتب أنه دُفع منها. من `Dividends::of` داخل $p --}}
@php
    use App\Support\Law\{Dividends, SpendPaper};
    use App\Support\Platform\Counted;
    $d = $p['dividend']; $cur = $d['currency'] ?? ''; $none = fn (?string $x) => $x === null || trim($x, '0.') === ''; $form = old('do') === 'pay' ? (old('document') ? 'paper' : 'word') : null;
    $tell = old('do') === 'whose'; $say = fn (array $o) => implode('، ', array_filter([$o['name'], $o['mark']]));
@endphp
<section class="sl-src" id="dividend" aria-labelledby="lw-div"><h3 id="lw-div">قسمةُ الأرباح</h3>
@if (isset($d['hidden']))<p class="wq-nil">المبالغُ تظهر لمن يحمل «الحقول الحسّاسة» على المحاضر.</p>
@else
    @if ($d['total'] !== null)<p class="lw-sum"><b class="mono">{{ SpendPaper::say($d['total'], $cur) }}</b> {{ $p['draft'] ? 'تُوزّع إن اعتُمد المحضر' : 'قُرّر توزيعُها' }}@if (! $p['draft'] && $d['left'] !== null)، و<b class="mono">{{ SpendPaper::say($d['left'], $cur) }}</b> منها لم يُكتب أنها دُفعت@endif</p>@if (! $p['draft'] && ! $none($d['over']))<p class="wq-say wn">كُتب أنه دُفع أكثرُ ممّا وُزّع بـ<b class="mono">{{ SpendPaper::say($d['over'], $cur) }}</b>. راجع الدفعات.</p>@endif @endif
    @if ($d['because'] === null)<p class="wq-nil">تُقسم على من كان يملك الكيانَ في يوم القرار (<bdi>{{ $a->decided_on->toDateString() }}</bdi>)، ولو تغيّر الملاكُ بعده.</p>
    @else<p class="wq-say wn">{{ Dividends::WHY[$d['because']] }}@if ($d['entity']) <a href="{{ route('law.entity', [$d['entity']->id] + ($a->decided_on->isBefore(today()) ? ['on' => $a->decided_on->toDateString()] : [])) }}#shareholder">افتح ملّاكَه في ذلك اليوم</a>@endif</p>@endif
    @if ($d['unseen'])<p class="wq-nil">وعلى المحضر {{ Counted::of($d['unseen'], 'payment') }} من مستندٍ لا يظهر لحسابك، فلا يُقال كم بقي.</p>@endif
    @if ($d['stray'])<p class="wq-say wn"><b class="mono">{{ SpendPaper::say($d['astray'], $cur) }}</b> كُتب أنها دُفعت ولا يُعرف لمن هي من ملّاك يوم القرار، فلا تُكتب دفعةٌ بعدها. قل لمن هي، أو أزلها إن كُتبت خطأً.</p>@endif
    @if ($d['owners'])<ul class="lw-l">@foreach ($d['owners'] as $o)
        <li class="lw-f"><div><b><bdi>{{ $o['name'] }}</bdi></b>@if ($o['mark'])<small><bdi>{{ $o['mark'] }}</bdi></small>@endif<small>يملك <bdi>{{ $o['share'] }}٪</bdi></small></div>
            <small>@if ($o['due'] !== null)له <b class="mono">{{ SpendPaper::say($o['due'], $cur) }}</b>@if (! $p['draft'] && $o['left'] !== null)@if (! $none($o['over']))، وكُتب أنه دُفع له <b class="mono">{{ SpendPaper::say($o['paid'], $cur) }}</b>، أي <b class="mono">{{ SpendPaper::say($o['over'], $cur) }}</b> فوق نصيبه@elseif ($none($o['left']))، وكُتب أنها دُفعت كلُّها@elseif ($none($o['paid']))، ولم يُكتب أنه دُفع له شيء@else، وبقي <b class="mono">{{ SpendPaper::say($o['left'], $cur) }}</b> لم يُكتب دفعُها@endif @endif
                @elseif (! $none($o['paid']))كُتب أنه دُفع له <b class="mono">{{ SpendPaper::say($o['paid'], $cur) }}</b>@endif</small></li>@endforeach</ul>@endif
    @if ($d['lines'])<h4 class="lw-h">ما كُتب أنه دُفع</h4><ul class="lw-l">@foreach ($d['lines'] as $l)
        <li class="lw-f"><div><b><bdi>{{ $l['name'] ?? 'مالكٌ لا يظهر لحسابك' }}</bdi></b><small>@foreach (array_values(array_filter([$l['day'], $l['reference'], $l['by'] ? 'كتبها ' . $l['by'] : null])) as $x){{ $loop->first ? '' : '، ' }}<bdi>{{ $x }}</bdi>@endforeach</small>@if ($l['why'])<small>{{ $l['why'] }}</small>@endif
                @if ($l['loose'])<small><b>لا يُعرف لمن هي</b> من ملّاك يوم القرار كما هم مكتوبون الآن.</small>@elseif ($l['none'])<small>ذهبت إلى من ليس من ملّاك يوم القرار، فلا تنقص نصيبَ أحدٍ منهم.</small>@elseif ($l['weak'])<small>تغيّرت حصّتُه بعدها وليس عليها رقمُ هويّةٍ يُثبت أنها له. إن كان المالكُ الآن غيرَه فقل لمن هي.</small>@endif
                @if ($l['said'])<small>قال لمن هي <bdi>{{ $l['said']['by'] ?? 'حسابٌ حُذف' }}</bdi> في <bdi>{{ $l['said']['on'] }}</bdi>: <bdi>{{ $l['said']['why'] }}</bdi></small>@endif</div>
            <small>@if ($l['doc'])@if ($l['doc']['url'])<a href="{{ $l['doc']['url'] }}"><bdi>{{ $l['doc']['label'] }}</bdi></a>@else<bdi>{{ $l['doc']['label'] }}</bdi>@endif @elseif ($l['state'] === 'word')<span class="bdg g">بلا مستند</span>@endif
                @if ($l['why'] === null)@if (! $none($l['paid']))<b class="mono">{{ SpendPaper::say($l['paid'], $cur) }}</b> دُفعت@endif @if (! $none($l['owed']))@if (! $none($l['paid']))و@endif<b class="mono">{{ SpendPaper::say($l['owed'], $cur) }}</b> لم تُدفع بعد@endif @endif</small>
            @if ($p['mayWrite'] && $d['mayTell'] && ($l['loose'] || $l['weak'] || ($l['said'] && $l['state'] !== 'unseen')))<details class="wq-more" @if ($tell && old('line') === $l['id']) open @endif><summary>{{ $l['said'] && ! $l['loose'] ? 'صحّح لمن هي' : 'قل لمن هي' }}</summary><form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="whose"><input type="hidden" name="line" value="{{ $l['id'] }}">
                <label>لمن هي؟<select class="inp" name="to" @if ($tell && old('line') === $l['id']) id="f-to" @endif required><option value="">اختر</option>@foreach ($d['owners'] as $o)<option value="{{ $o['id'] }}" @selected($tell && old('line') === $l['id'] && old('to') === $o['id'])>{{ $say($o) }}</option>@endforeach<option value="{{ Dividends::NONE }}" @selected($tell && old('line') === $l['id'] && old('to') === Dividends::NONE)>ليس من ملّاك ذلك اليوم</option></select></label>
                <label class="wide">كيف عُرف؟<input class="inp" name="reason" maxlength="300" value="{{ $tell && old('line') === $l['id'] ? old('reason') : '' }}" required></label><p class="wide"><button class="btn">احفظ</button></p></form></details>@endif
            @if ($p['mayWrite'])<details class="wq-more" @if (! $tell && old('line') === $l['id']) open @endif><summary>أزلها</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="unpay"><input type="hidden" name="line" value="{{ $l['id'] }}"><label>لماذا تُزال؟<input class="inp" name="reason" maxlength="300" value="{{ ! $tell && old('line') === $l['id'] ? old('reason') : '' }}" required></label><button class="btn">أزلها من الحساب</button></form></details>@endif</li>@endforeach</ul>@endif
    @if ($p['mayPay'] && $d['payable'])
    <div class="wq-do">
        @if ($p['documents'])<details class="wq-more" @if ($form === 'paper') open @endif><summary>اربط مستندَ صرف</summary><form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="pay">
            @include('law._dividend_owner', ['mine' => $form !== 'word'])
            <label class="wide">المستند<select class="inp" name="document" id="f-document" required><option value="">اختر</option>@foreach ($p['documents'] as $id => $x)<option value="{{ $id }}" @selected(old('document') === (string) $id)>{{ $x }}</option>@endforeach</select></label>
            <p class="wide"><button class="btn p">اربطه</button></p></form></details>@endif
        <details class="wq-more" @if ($form === 'word') open @endif><summary>دُفعت بلا مستندٍ في النظام</summary><form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="pay">
            @include('law._dividend_owner', ['mine' => $form === 'word' || ! $p['documents']])
            <label>المبلغ ({{ $cur }})<input class="inp mono" name="amount" id="f-amount" inputmode="decimal" value="{{ old('amount') }}" required></label>
            <label>يومُ الدفع<input class="inp mono" type="date" name="paid_on" id="f-paid_on" min="{{ $a->decided_on->toDateString() }}" max="{{ today()->toDateString() }}" value="{{ old('paid_on') }}" required></label>
            <label>رقمُ التحويل أو الشيك<input class="inp mono" name="reference" id="f-reference" maxlength="120" value="{{ old('reference') }}" required></label>
            <p class="wide"><button class="btn p">اكتبها</button></p></form></details></div>
    <p class="wq-nil">هذه الصفحةُ تكتب ما وقع. لا تدفع شيئاً ولا تكتب قيداً في الدفاتر.</p>
    @endif
@endif</section>
