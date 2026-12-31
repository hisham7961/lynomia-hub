{{-- الامتثالُ لشركةٍ مفعَّلة. $s من `DutyScreen::read` --}}
@php
    use App\Support\Insights\Duties\{DutyJudge, PlanBook};
    use App\Support\Platform\Counted;
    // العددُ كبيراً ومعدودُه تحته: «3» ثم «أيّام تأخير»، و«يومين» كلمةً واحدة
    $late = function (?int $d) {
        if ($d === null) return null;
        if ($d === 0) return ['اليوم', ''];
        $x = explode(' ', Counted::of(abs($d), 'day'), 2);
        $w = $d < 0 ? ' تأخير' : ' حتى الموعد';

        return is_numeric($x[0]) ? [$x[0], $x[1] . $w] : ($d === 2 || $d === -2 ? ['2', 'يومان' . $w] : ['1', 'يوم' . $w]);
    };
    $who = fn (array $x) => $x['owner_id'] ? ($s['people'][$x['owner_id']] ?? '—') : null;
    $his = fn (array $x) => $who($x) ?? ($x['owner_hidden'] ? 'لا يظهر لك' : 'بلا مسؤول');
    $go = fn (string $t, array $q = []) => route('compliance.board', ['company' => $company, 'tab' => $t] + $q);
    $money = fn (string $v, string $c) => \App\Support\Money\Money::group($v) . ' ' . $c;
@endphp
@if (count($companies) > 1)
<form method="GET" action="{{ route('compliance.board') }}" class="sl-ask" aria-label="اختيار الشركة"><input type="hidden" name="tab" value="{{ $tab }}">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $c)<option value="{{ $id }}" @selected($id === $company)>{{ $c }}</option>@endforeach</select></label><button class="btn">عرض</button></form>
@endif
<nav class="tabs" aria-label="أقسام الامتثال">@foreach ($tabs as $k => $x)<a class="tab {{ $k === $tab ? 'on' : '' }}" @if ($k === $tab) aria-current="page" @endif href="{{ $go($k) }}">{{ $x }}@if (($n = ['duties' => count($s['duties']), 'risks' => count($s['risks']), 'plans' => count($s['plans']), 'procedures' => count($s['procedures'])][$k] ?? 0) > 0) <b>{{ $n }}</b>@endif</a>@endforeach</nav>

@if ($tab === 'week')
<section class="sl-why" aria-labelledby="cb-h"><h3 id="cb-h">يحتاج قراراً هذا الأسبوع</h3>
@if ($s['week'] === [])
    <p class="sub">لا شيءَ متأخّرٌ ولا مستحقٌّ خلال أسبوع@if ($s['duties'] === [] && $s['risks'] === [] && $s['plans'] === [])، ولم يُسجَّل لهذه الشركة التزامٌ ولا خطرٌ ولا خطّةٌ بعد@endif.</p>
@else
    <ol class="wq-notes">@foreach (array_slice($s['week'], 0, \App\Support\Insights\Duties\DutyScreen::MAX) as $w)@php $t = $late($w['days']); @endphp
        <li class="{{ $w['tone'] === 'bad' ? 'late' : 'soon' }} {{ $t ? '' : 'nt' }}">
            @if ($t)<time datetime="{{ $w['day'] }}"><b class="{{ $w['days'] === 0 ? 'cb-td' : '' }}">{{ $t[0] }}</b>{{ $t[1] }}<small class="mono">{{ $w['day'] }}</small></time>@else<span class="cb-k">{{ ['risk' => 'خطر', 'plan' => 'خطّة', 'version' => 'اعتماد', 'extract' => 'عقد', 'many' => 'مجموعة'][$w['kind']] ?? 'التزام' }}</span>@endif
            <div><a href="{{ $w['url'] }}">{{ $w['title'] }}</a><p>{{ $w['why'] }}</p>@if ($w['owner_id'])<p>المسؤول: {{ $who($w) }}</p>@endif</div>
            @if ($w['do'])<p class="wq-if"><small>المطلوب</small><a href="{{ $w['do'] }}">{{ $w['act'] }}</a></p>@endif</li>@endforeach</ol>
    @if (($more = count($s['week']) - \App\Support\Insights\Duties\DutyScreen::MAX) > 0)<p class="sub">وبقي {{ Counted::of($more, 'case') }} في الأقسام أعلاه.</p>@endif
@endif
</section>
@foreach ($next as $f)@include('companysales._followup', ['next' => $f['state'], 'fuWhat' => $f['what'], 'action' => route('compliance.followup'), 'reject' => route('compliance.followup.reject'), 'fresh' => $f['what'] === 'plans' ? 'تابِع الخطط بمهمّة' : 'تابِع ما يحتاج عملاً بمهمّة', 'why' => 'اقترحها الراصدُ الصباحيّ ممّا في هذه الشاشة. لا تُنشأ حتى تعتمدها.', 'fuAbout' => 'أعدادٌ بلا عناوين، لأن المسؤول قد لا يملك رؤيةَ السجلّات.', 'fuNo' => $loop->index])@endforeach

@elseif ($tab === 'duties')
<nav class="tabs sub" aria-label="حالُ الالتزام"><a class="tab {{ $state === '' ? 'on' : '' }}" href="{{ $go('duties') }}">الكلّ</a>@foreach (DutyJudge::STATES as $k => $x)@if ($s['counts'][$k])<a class="tab {{ $k === $state ? 'on' : '' }}" href="{{ $go('duties', ['state' => $k]) }}">{{ $x }} {{ $s['counts'][$k] }}</a>@endif @endforeach</nav>
@if ($list->isEmpty())<p class="wq-nil">{{ $s['duties'] === [] ? 'لا التزاماتٍ مسجَّلةٌ لهذه الشركة.' : 'لا التزامَ في هذه الحال.' }}</p>
@else<div class="tblwrap cb-t"><table class="tbl"><thead><tr><th scope="col">الالتزام</th><th scope="col">الحالة</th><th scope="col">الموعد</th><th scope="col">المسؤول</th></tr></thead><tbody>
    @foreach ($list as $d)<tr><td><a href="{{ route('m.show', [$d['module'], $d['id']]) }}#proof">{{ $d['title'] }}</a><small class="sub cb-l">{{ $d['kind'] }}@if ($d['authority'])، {{ $d['authority'] }}@endif</small></td>
        <td><span class="bdg {{ DutyJudge::TONES[$d['state']] }}">{{ DutyJudge::STATES[$d['state']] }}</span><small class="sub cb-l">{{ $d['why'] }}</small>@if ($d['claim'])<small class="sub cb-l">{{ $d['claim'] }}</small>@endif</td>
        <td>@if ($d['deadline'])<span class="mono">{{ $d['deadline'] }}</span>@else — @endif @if ($d['every'])<small class="sub cb-l">كلَّ {{ Counted::of($d['every'], 'month') }}</small>@endif @foreach ($d['notes'] as $x)<small class="sub cb-l">{{ $x }}</small>@endforeach</td><td>{{ $his($d) }}</td></tr>@endforeach</tbody></table></div>
{{ $list->links('partials.pagination') }}@endif

@elseif ($tab === 'risks')
@if ($s['risks'] === [])<p class="wq-nil">لا خطرَ مفتوحاً مسجَّلاً لهذه الشركة.</p>
@else
<p class="wq-say"><b>التعرّضُ المعروف:</b> @forelse ($s['totals']['known'] as $c => $v)<span class="mono">{{ $money($v, $c) }}</span>{{ $loop->last ? '' : '، ' }}@empty غير معروف@endforelse @if ($s['totals']['unknown'])، و{{ Counted::of($s['totals']['unknown'], 'risk') }} لا يُعرف مبلغُه@endif. كلُّ عملةٍ وحدَها، بلا تحويل.@if ($s['totals']['note']) {{ $s['totals']['note'] }}.@endif</p>
<div class="tblwrap cb-t"><table class="tbl"><thead><tr><th scope="col">الخطر</th><th scope="col">الدرجة</th><th scope="col">التعرّض</th><th scope="col">المراجعة</th><th scope="col">المسؤول</th></tr></thead><tbody>
    @foreach ($list as $x)<tr><td><a href="{{ route('m.show', ['issues', $x['id']]) }}">{{ $x['title'] }}</a>@if ($x['controls'])<small class="sub cb-l">الضوابط: {{ \Illuminate\Support\Str::limit($x['controls'], 90) }}</small>@endif</td>
        <td>@if ($x['score'])<span class="bdg {{ $x['tone'] }}">{{ $x['score'] }}/16، {{ $x['band'] }}</span><small class="sub cb-l">{{ $x['likelihood'] }}، أثرُه {{ $x['severity'] }}</small>@else {{ $x['score_hidden'] ? 'محجوبةٌ عنك' : 'لم يُقيَّم' }} @endif</td>
        <td>@if ($x['amount'] !== null)<span class="mono">{{ $money($x['amount'], (string) $x['currency']) }}</span><small class="sub cb-l">{{ $x['basis'] ?? 'بلا بيان مصدره' }}</small>@else<small class="sub">{{ $x['amount_why'] }}</small>@endif</td>
        <td><span class="mono">{{ $x['review_on'] ?? '—' }}</span>@if ($said = $x['needs'] ?? $x['hidden_note'])<small class="sub cb-l">{{ $said }}</small>@endif</td><td>{{ $his($x) }}</td></tr>@endforeach</tbody></table></div>
{{ $list->links('partials.pagination') }}@endif

@if ($s['closed_bare'] !== [])<details class="wq-more"><summary>مغلقٌ بلا دليلٍ قائم: {{ Counted::of(count($s['closed_bare']), 'risk') }}</summary><p class="wq-nil">أُغلق قبل أن يُطلب الدليل، أو سقط دليلُه بعد إغلاقه. أسنِد دليلَه أو أعد فتحَه.</p><ul>@foreach (array_slice($s['closed_bare'], 0, 50) as $x)<li><a href="{{ route('m.show', ['issues', $x['id']]) }}#proof">{{ $x['title'] }}</a></li>@endforeach</ul></details>@endif

@elseif ($tab === 'plans')
@if (hub_can(auth()->user(), 'policies', 'a'))<p><a class="btn sm" href="{{ route('m.create', ['policies', 'companyId' => $company, 'cat' => \App\Support\Insights\Duties\Written::PLAN]) }}">أضف خطّة</a></p>@endif
@if ($s['plans'] === [])<p class="wq-nil">لا خطّةَ استمراريةٍ لهذه الشركة. الخطّةُ سجلٌّ في «السياسات» بتصنيف «خطة استمرارية».</p>
@else<div class="tblwrap cb-t"><table class="tbl"><thead><tr><th scope="col">الخطّة</th><th scope="col">الحالة</th><th scope="col">زمن التعافي</th><th scope="col">تعتمد على</th><th scope="col">آخر تمرين</th></tr></thead><tbody>
    @foreach ($s['plans'] as $p)<tr><td><a href="{{ route('m.show', ['policies', $p['id']]) }}#written">{{ $p['title'] }}</a>@if ($p['covers'])<small class="sub cb-l">{{ $p['covers'] }}</small>@endif</td>
        <td><span class="bdg {{ PlanBook::TONES[$p['state']] }}">{{ PlanBook::STATES[$p['state']] }}</span>@if ($p['due'])<small class="sub cb-l">{{ $p['days'] < 0 ? 'كان موعدُه' : 'التمرينُ القادم' }} <span class="mono">{{ $p['due'] }}</span></small>@endif</td>
        <td>{{ $p['rto_hours'] === null ? '—' : Counted::of($p['rto_hours'], 'hour') }}</td>
        <td>@forelse ($p['deps'] as $x)<a class="cb-l" href="{{ route('m.show', ['deps', $x['id']]) }}">{{ $x['title'] }}</a>@if ($x['slower'])<small class="cb-l txt-bad">تعافيها {{ Counted::of($x['rto_hours'], 'hour') }}، أبطأ من الخطّة</small>@endif @empty{{ $p['deps_hidden'] ? '' : '—' }}@endforelse @if ($p['deps_hidden'])<small class="sub cb-l">و{{ $p['deps_hidden'] }} لا تظهر لحسابك</small>@endif</td>
        <td>@if ($p['last']){{ $p['last']['outcome_label'] }} <small class="sub cb-l"><span class="mono">{{ $p['last']['day'] }}</span>، {{ $p['last']['kind_label'] }}</small>@else لم تُتمرَّن@endif</td></tr>@endforeach</tbody></table></div>@endif

@elseif ($tab === 'procedures')
@if (hub_can(auth()->user(), 'policies', 'a'))<p><a class="btn sm" href="{{ route('m.create', ['policies', 'companyId' => $company, 'cat' => \App\Support\Insights\Duties\Written::PROCEDURE]) }}">أضف إجراءً</a></p>@endif
@if ($s['procedures'] === [])<p class="wq-nil">لا إجراءَ عملٍ مكتوباً لهذه الشركة. الإجراءُ سجلٌّ في «السياسات» بتصنيف «إجراء عمل».</p>
@else<div class="tblwrap cb-t"><table class="tbl"><thead><tr><th scope="col">الإجراء</th><th scope="col">النسخة النافذة</th><th scope="col">ما ينتظر</th><th scope="col">المراجعة</th><th scope="col">المسؤول</th></tr></thead><tbody>
    @foreach ($s['procedures'] as $p)<tr><td><a href="{{ route('m.show', ['policies', $p['id']]) }}#written">{{ $p['title'] }}</a>@if ($p['ack'])<small class="sub cb-l">يُقرّ الموظفون بقراءته</small>@endif</td>
        <td>@if ($p['version'])النسخة {{ $p['version'] }}<small class="sub cb-l mono">{{ $p['approved_on'] }}</small>@else{{ $p['claimed'] ? 'مكتوبٌ «سارية»، ' . \App\Support\Insights\Duties\Written::CLAIMED : 'لا نسخةَ معتمدة' }}@endif</td>
        <td>{{ $p['waiting'] ? 'نسخةٌ بانتظار الاعتماد' : ($p['draft'] ? 'مسودة' : '—') }}</td><td><span class="mono {{ $p['review_late'] ? 'txt-bad' : '' }}">{{ $p['review'] ?? '—' }}</span></td><td>{{ $his($p) }}</td></tr>@endforeach</tbody></table></div>@endif

@elseif ($tab === 'calendar')
@include('compliance._calendar')
@endif
