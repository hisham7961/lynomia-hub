{{-- تقديماتُ سجلِّ امتثال: $p من `FilingActions::panel` --}}
@php
    use App\Models\ComplianceFiling;
    $post = route('compliance.filing', $p['item']->id); $was = old('filing'); $did = old('do');
@endphp
<section class="sl-src lw-c" id="filings"><h3>ما يُقدَّم للجهة</h3>
@if (! $p['rows'])<p class="wq-nil">لم يُفتح تقديمٌ على هذا السجلّ.</p>@endif
<ul class="lw-l">@foreach ($p['rows'] as $f)@php $x = $p['forms'][$f['id']] ?? null; $mine = $was === $f['id']; @endphp
<li class="lw-f" id="f-{{ $f['id'] }}"><div><b>{{ $f['amends'] ? 'تصحيحُ' : 'تقديمُ' }} الفترة من <bdi>{{ $f['from'] }}</bdi> إلى <bdi>{{ $f['to'] }}</bdi></b>
        <small><span class="bdg {{ $f['done'] ? 'ok' : ($f['state'] === 'dropped' ? '' : 'wn') }}">{{ $f['state'] === 'filed' && ! $f['done'] ? 'قُدّم، وسقط إيصالُه' : ComplianceFiling::STATES[$f['state']] }}</span>@if ($f['needs']) {{ $f['needs'] }}@endif</small>
        @if ($f['returned'] && $f['state'] === 'draft')<small>أُعيد: {{ $f['returned'] }}</small>@endif @if ($f['ended'])<small>تُرك: {{ $f['ended'] }}</small>@endif
        @if ($f['summary'])<small>{{ $f['summary'] }}</small>@endif</div>
    <div><small>عن: {{ $f['entity'] ?? 'كيانٌ لا يظهر لحسابك' }}</small>@if ($f['due'])<small>موعدُه <bdi>{{ $f['due'] }}</bdi></small>@endif
        <small>بقول: @if ($f['basis']['version'])<a href="{{ route('law.rules.version', $f['basis']['version']) }}">{{ $f['basis']['says'] }}</a>@else{{ $f['basis']['says'] }}@endif @if ($f['basis']['why'])({{ $f['basis']['why'] }})@endif</small>
        <small>الورقة: @if ($f['paper'])<a href="{{ route('att.dl', $f['paper']['id']) }}">{{ $f['paper']['name'] }}</a>@else{{ $f['paper_note'] }}@endif</small>
        <small>أعدّه {{ $f['by']['prepared'] }}@if ($f['by']['decided'])، واعتمده {{ $f['by']['decided'] }} في <bdi>{{ $f['decided_on'] }}</bdi>@endif</small>
        @if ($f['filed_on'])<small>قُدّم في <bdi>{{ $f['filed_on'] }}</bdi>، سجّله {{ $f['by']['filed'] }}@if ($f['reference'])، رقمُه <bdi>{{ $f['reference'] }}</bdi>@endif. {{ $f['receipt'] }}.</small>@endif
        @if ($f['result'])<small>{{ ComplianceFiling::RESULTS[$f['result']] }} في <bdi>{{ $f['result_on'] }}</bdi>: {{ $f['result_note'] }}</small>@endif</div>
@if ($x)
    @if ($p['writes'] && $f['state'] === 'draft' && $x['lacks'])<small>ينقصه: {{ implode('، ', $x['lacks']) }}.</small>@endif
    @if ($x['why'])<small>{{ $x['why'] }}</small>@endif @if ($x['stuck'] && $x['stuck'] !== $f['needs'])<small>{{ $x['stuck'] }}</small>@endif
    <div class="wq-do">
        @if ($p['writes'] && $f['state'] === 'draft' && ! $x['lacks'])<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="send"><input type="hidden" name="filing" value="{{ $f['id'] }}"><button class="btn p">أرسله للقرار</button></form>@endif
        @if ($x['decides'] && $f['state'] === 'waiting' && $x['why'] === null)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="approve"><input type="hidden" name="filing" value="{{ $f['id'] }}"><input type="hidden" name="seen" value="{{ $x['seen'] }}"><button class="btn p" data-confirm="تعتمد ما قرأتَه هنا وورقتَه كما هي. يقدّمه إنسانٌ عند الجهة بعد ذلك.">قرأتُه وورقتَه، أعتمده</button></form>@endif
        @if ($p['writes'] && $f['state'] === 'approved' && $x['stuck'] === null)<details class="wq-more" @if ($mine && $did === 'record') open @endif><summary>قدّمتُه، أسجّل إيصالَه</summary><form method="POST" action="{{ $post }}" enctype="multipart/form-data" class="wq-invite">@csrf<input type="hidden" name="do" value="record"><input type="hidden" name="filing" value="{{ $f['id'] }}">
            <label>يومُ التقديم<input class="inp mono" type="date" name="filed_on" max="{{ today()->toDateString() }}" value="{{ $mine ? old('filed_on') : '' }}" required></label><label>رقمُه عند الجهة<input class="inp" name="reference" maxlength="120" value="{{ $mine ? old('reference') : '' }}"></label>
            <label>الإيصال<input class="inp" type="file" name="file" required></label><label>الموعدُ القادمُ للالتزام<input class="inp mono" type="date" name="next_due" value="{{ $mine ? old('next_due') : '' }}"></label>@include('compliance._filing_shared')<button class="btn p">سجّل التقديم</button></form></details>@endif
        @if ($p['writes'])<details class="wq-more" @if ($mine && $did === 'write') open @endif><summary>{{ $f['state'] === 'draft' ? 'أكمله أو عدّله' : 'عدّله ويعود إلى الإعداد' }}</summary>@include('compliance._filing_form', ['do' => 'write', 'of' => $x['raw'], 'veiled' => $x['veiled'], 'applying' => $x['applying'], 'back' => $mine && $did === 'write'])</details>@endif
        @if (($x['decides'] || $p['writes']) && $f['state'] !== 'draft')@include('compliance._filing_why', ['do' => 'return', 'say' => 'أعده إلى الإعداد', 'ask' => 'ما الذي يُصحَّح فيه؟ يقرؤه من يقرأ السجلّ'])@endif
        @if ($p['writes'])@include('compliance._filing_why', ['do' => 'drop', 'say' => 'اتركه', 'ask' => 'لماذا لا يُقدَّم؟'])@endif</div>
@elseif ($p['writes'] && $f['state'] === 'filed')
    <div class="wq-do">@if (! $f['done'])<details class="wq-more" @if ($mine && $did === 'receipt') open @endif><summary>ارفع إيصالاً بديلاً</summary><form method="POST" action="{{ $post }}" enctype="multipart/form-data" class="wq-invite">@csrf<input type="hidden" name="do" value="receipt"><input type="hidden" name="filing" value="{{ $f['id'] }}"><label>الإيصال<input class="inp" type="file" name="file" required></label>@include('compliance._filing_shared')<button class="btn p">احفظه</button></form></details>@endif
        @if (! $f['result'])<details class="wq-more" @if ($mine && $did === 'answer') open @endif><summary>سجّل جوابَ الجهة</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="answer"><input type="hidden" name="filing" value="{{ $f['id'] }}">
            <label>ما قالته<select class="inp" name="result" required><option value="">اختر</option>@foreach (ComplianceFiling::RESULTS as $k => $n)<option value="{{ $k }}" @selected($mine && old('result') === $k)>{{ $n }}</option>@endforeach</select></label><label>يومُ جوابها<input class="inp mono" type="date" name="result_on" min="{{ $f['filed_on'] }}" max="{{ today()->toDateString() }}" value="{{ $mine ? old('result_on') : '' }}" required></label><label class="wide">كيف عرفتَه<input class="inp" name="result_note" maxlength="500" value="{{ $mine ? old('result_note') : '' }}" required></label><button class="btn">احفظه</button></form></details>@endif
        @if (! $p['open'])<details class="wq-more" @if ($mine && $did === 'amend') open @endif><summary>افتح تصحيحاً له</summary>@include('compliance._filing_form', ['do' => 'amend', 'of' => null, 'applying' => $p['applying'], 'back' => $mine && $did === 'amend'])</details>@endif</div>
@endif</li>@endforeach</ul>
@if ($p['writes'] && ! $p['open'])
    @if ($p['entity'] === null)<p class="wq-nil">لا كيانَ قانونيّاً متحقَّقاً منه لهذه الشركة يظهر لحسابك، فلا يُفتح تقديم. يُربط من الملف القانوني.</p>
    @else<details class="wq-more" @if ($did === 'open') open @endif><summary>افتح تقديماً لفترة</summary><p class="wq-nil">عن {{ $p['entity'] }}، وموعدُه موعدُ هذا السجلّ.</p>@include('compliance._filing_form', ['do' => 'open', 'of' => null, 'f' => null, 'applying' => $p['applying'], 'back' => $did === 'open'])</details>@endif
@endif
@if ($errors->any() && in_array($did, ['open', 'amend', 'write', 'send', 'approve', 'return', 'record', 'receipt', 'answer', 'drop'], true))<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif
</section>
