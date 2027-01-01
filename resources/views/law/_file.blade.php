{{-- ملفُّ الكيان: ما يقترب، ومن هو، ومن يملكه، وما لا نعرفه، ثم بقيةُ ما كُتب. من `EntityPage::file` --}}
@php
    use App\Support\Insights\Duties\DutyJudge;
    use App\Support\Law\{EntityDesk, Gaps, LawDates};
    use App\Support\Law\Facts\{FactKey, FactShape};
    use App\Support\Platform\Counted;
    $post = route('law.act', $e->id); $may = $mayWrite && ! $isPast;
    $link = fn (string $key, array $q = []) => route('law.fact', ['of' => 'entity', 'id' => $e->id, 'key' => $key] + $q);
    // ما له حالٌ واحدةٌ لا يُكتب مرّتين، بل يُغيَّر من صفِّه. والرخصُ في سجلِّها
    $write = fn (string $k) => $may && $k !== 'licence' && (! isset($rows[$k]) || (FactKey::KEYS[$k]['one'] ?? null) !== []) ? $link($k) : null;
    $to = fn ($f) => $may ? route('law.fact', ['of' => 'entity', 'id' => $e->id, 'fact' => $f->id]) : null;
    $see = array_diff_key(EntityDesk::said($then), ['kind' => 1, 'status' => 1], array_flip($hidden));
    $owned = ['shareholder', 'share_capital', 'beneficial_owner', 'related_party']; $rest = array_diff_key($rows, array_flip($owned));
    $bad = array_filter($gaps, fn ($g) => $g['state'] !== 'ok'); $good = array_filter($gaps, fn ($g) => $g['state'] === 'ok');
    // ما لا يُسأل عنه ولم يُكتب بعد، ليُكتب إن وُجد
    $also = $may ? array_values(array_filter(FactKey::of('entity'), fn ($k) => ! isset($rows[$k]) && ! in_array($k, [...$owned, ...FactKey::NONE], true) && ($private || ! FactKey::isPrivate($k)) && ! in_array($k, array_column($bad, 'key'), true))) : [];
    $blind = array_filter([$kept === null ? 'السجلات والرخص' : null, $cases === null ? 'القضايا' : null, $letters === null ? 'المراسلات' : null]);
    $first = $companies['rows']->first(); $off = array_diff(array_merge(...array_map('array_keys', array_values($differences))), ['name_ar', 'name_en']);
@endphp
@if ($isPast)<p class="wq-say wn"><b>هكذا كان الملفُّ في <bdi>{{ $day }}</bdi></b> بما هو مكتوبٌ فيه اليوم. <a href="{{ route('law.entity', $e->id) }}">عُد إلى اليوم</a></p>@endif

@foreach ($waiting as $w)
<section class="sl-next"><h3>{{ $w['company'] ? "ربطٌ بـ«{$w['company']}» ينتظر التحقق" : 'ربطٌ بشركةٍ لا تظهر لحسابك ينتظر التحقق' }}</h3>
    <p>{{ $w['by'] ? "اقترحه {$w['by']}." : '' }} {{ $w['link']->basis }} لا يفتح الملفَّ لأهل الشركة حتى يُتحقَّق منه.</p>
    @if ($w['theirs'])<div class="tblwrap cb-t"><table class="tbl"><thead><tr><th scope="col"></th><th scope="col">في هذا الملفّ</th><th scope="col">في صفحة الشركة</th></tr></thead><tbody>
        @foreach (array_intersect_key(EntityDesk::SAYS, array_filter($w['theirs'] + $see)) as $f => $l)@continue (in_array($f, ['place', 'dissolved_on'], true))<tr><th scope="row">{{ $l }}</th><td class="{{ isset($w['differences'][$f]) ? 'lw-diff' : '' }}"><bdi>{{ EntityDesk::say($f, $see[$f] ?? null) ?: '—' }}</bdi></td><td class="{{ isset($w['differences'][$f]) ? 'lw-diff' : '' }}"><bdi>{{ EntityDesk::say($f, $w['theirs'][$f] ?? null) ?: '—' }}</bdi></td></tr>@endforeach</tbody></table></div>@endif
    @if ($w['unknown'])<p class="wq-say wn">لا يُعرف من كتب {{ ['entity' => 'هويّةَ الكيان في هذا الملفّ', 'company' => 'هويّةَ الشركة في صفحتها', 'entity company' => 'هويّةَ الكيان ولا هويّةَ الشركة'][implode(' ', $w['unknown'])] }} كما هي الآن. قابِلها بورقتها الرسمية قبل أن تتحقّق.</p>@endif
    @if ($w['why'] === null && \App\Support\Group\Hands::isTold())<p class="sub">{{ \App\Support\Group\Hands::BEFORE }}</p>@endif
    <div class="wq-do">@if ($w['why'] === null)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="verify"><input type="hidden" name="link" value="{{ $w['link']->id }}"><input type="hidden" name="seen" value="{{ $w['seen'] }}"><button class="btn p" data-confirm="هما الشخصُ القانونيّ نفسُه؟ يُفتح الملفُّ لكلِّ من يقرأ ملفَّ هذه الشركة.">هما واحد، تحقّقتُ منه</button></form>@endif
        @if ($mayWrite)<details class="wq-more" @if (old('do') === 'unlink' && old('link') === $w['link']->id) open @endif><summary>رُدَّ الاقتراح</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="unlink"><input type="hidden" name="link" value="{{ $w['link']->id }}"><label>لماذا؟<input class="inp" name="reason" maxlength="300" value="{{ old('reason') }}" required></label><button class="btn">رُدَّه</button></form></details>@endif</div>
    @if ($w['why'] !== null)<p class="wq-nil">{{ $w['why'] }}</p>@endif</section>
@endforeach

<div class="{{ $near ? 'lw-top' : '' }}">
@if (! $isPast)
<section class="sl-why" aria-labelledby="lw-near"><h3 id="lw-near">ما يقترب موعدُه</h3>
    @if ($near)@include('law._near')
    @else<p class="sub">لا موعدَ فات ولا يقترب ممّا يظهر لك.</p>@endif
    @if ($blind)<p class="wq-nil">ولا تظهر لحسابك مواعيدُ {{ implode(' و', $blind) }}.</p>@endif</section>
@endif
<section class="sl-src" aria-labelledby="lw-who"><h3 id="lw-who">من هو</h3>
    <dl>@foreach ($see as $f => $x)@if ($x !== null)<div><dt>{{ EntityDesk::SAYS[$f] }}</dt><dd><bdi>{{ EntityDesk::say($f, $x) }}</bdi>
            @foreach ($differences as $id => $diff)@if (isset($diff[$f]))<small class="lw-there">في صفحة «{{ $names[$id] ?? 'الشركة' }}»: <bdi class="{{ in_array($f, $off, true) ? 'lw-diff' : '' }}">{{ $diff[$f][1] }}</bdi></small>@endif @endforeach</dd></div>@endif @endforeach
        @if (! $isPast)<div><dt>شركاتُه</dt><dd>@foreach ($companies['rows'] as $c)<a href="{{ route('m.show', ['companies', $c->id]) }}">{{ $names[$c->id] ?? 'شركة' }}</a>{{ $loop->last ? '' : '، ' }}@endforeach
            @if ($companies['hidden']){{ $companies['rows']->isEmpty() ? '' : 'و' }}{{ Counted::of($companies['hidden'], 'company') }} لا تظهر لحسابك@elseif ($companies['rows']->isEmpty())لم يُربط بشركةٍ بعد@endif</dd></div>@endif
        @if (filled($e->notes) && ! $isPast)<div><dt>ملاحظات</dt><dd>{!! nl2br(e($e->notes)) !!}</dd></div>@endif</dl>
    @if ($off)<p class="wq-nil">ما تقوله صفحةُ الشركة غيرَ ما هنا لا يُصحَّح من نفسه. راجع السجلَّ التجاريّ وعدّل الخطأ منهما.</p>@endif
    @if ($may && ($linkable || $links))@if (\App\Support\Group\Hands::isTold())<p class="sub">{{ \App\Support\Group\Hands::BEFORE }}</p>@endif @endif
    @if ($may)<div class="wq-do">
        @if ($linkable)<details class="wq-more" @if (old('do') === 'propose') open @endif><summary>اربطه بشركة</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="propose">
            <label>الشركة<select class="inp" name="company" id="f-company" required><option value="">اختر</option>@foreach ($linkable as $id => $n)<option value="{{ $id }}" @selected(old('company') === (string) $id)>{{ $n }}</option>@endforeach</select></label>
            <label>من أين عرفت؟<input class="inp" name="basis" maxlength="500" value="{{ old('basis') }}" placeholder="مثل: رقمُ السجل واحدٌ في الرخصتين"></label><button class="btn p">اقترح الربط</button></form></details>@endif
        @foreach ($companies['rows'] as $c)@if (isset($links[$c->id]))<details class="wq-more" @if (old('do') === 'unlink' && old('link') === $links[$c->id]) open @endif><summary>{{ $companies['rows']->count() > 1 ? 'أنهِ ربطَ «' . ($names[$c->id] ?? 'الشركة') . '»' : 'أنهِ الربط' }}</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="unlink"><input type="hidden" name="link" value="{{ $links[$c->id] }}">
            <label>لماذا؟<input class="inp" name="reason" maxlength="300" value="{{ old('do') === 'unlink' ? old('reason') : '' }}" required></label><button class="btn" data-confirm="إنهاء الربط يغلق الملفَّ عن أهل هذه الشركة. متابعة؟">أنهِ الربط</button></form></details>@endif @endforeach</div>@endif</section>
</div>

@include('law._open', ['of' => $cases, 'module' => 'cases', 'title' => 'القضايا والنزاعات', 'one' => 'suit', 'none' => 'لا قضيةَ مفتوحة. ', 'ended' => 'وانتهت', 'all' => 'افتح سجلَّ القضايا'])
@include('law._open', ['of' => $letters, 'module' => 'letters', 'title' => 'المراسلات الرسمية', 'one' => 'letter', 'none' => 'لا مراسلةَ مفتوحة. ', 'ended' => 'وأُغلقت', 'all' => 'افتح سجلَّ المراسلات'])
@if ($acts && $acts['rows'])
<section class="sl-src" id="acts" aria-labelledby="lw-acts"><h3 id="lw-acts">محاضرُه الرسمية</h3>
    <ul class="lw-l">@foreach ($acts['rows'] as $x)<li class="lw-f"><div><a href="{{ $x['url'] }}">{{ $x['title'] }}</a>@if ($x['about'] || $x['on'])<small>{{ $x['about'] }}@if ($x['about'] && $x['on'])، @endif<bdi>{{ $x['on'] }}</bdi></small>@endif</div>@if ($x['status'])<small><span class="bdg {{ hub_tone($x['status']) }}">{{ $x['status'] }}</span></small>@endif</li>@endforeach</ul>
    <p class="wq-nil">@if ($acts['count'] > count($acts['rows']))هذه أحدثُها، وهي كلُّها {{ Counted::of($acts['count'], 'minute_book') }}. @endif<a href="{{ route('m.index', 'acts') }}">افتح سجلَّ المحاضر</a></p></section>
@endif

<section class="sl-src" id="shareholder" aria-labelledby="lw-own"><h3 id="lw-own">من يملكه</h3>
@if (! $private)<p class="wq-nil">الملاكُ ورأسُ المال والأشخاصُ والحساباتُ تظهر لمن يحمل إذنَ الخاصّ.</p>
@else
    @if ($ownership['state'] === 'unknown')<p class="wq-nil">لا نعرف. لم يُكتب مالكٌ {{ $isPast ? 'في ذلك اليوم' : 'بعد' }}.</p>
    @else @foreach ($ownership['classes'] as $c)
        @if ($c['class'] !== '' || count($ownership['classes']) > 1)<h4 class="lw-h">{{ $c['class'] ?: 'بلا فئة' }}</h4>@endif
        <ul class="wq-bars lw-own">@foreach ($c['holders'] as $f)@php $v = $f->said(); $x = array_diff_key(FactShape::details('shareholder', $v), ['النسبة ٪' => 1, 'فئة الحصص' => 1]); @endphp
            <li><span>@if ($to($f))<a href="{{ $to($f) }}"><bdi>{{ $v['name'] ?? '•••' }}</bdi></a>@else<bdi>{{ $v['name'] ?? '•••' }}</bdi>@endif
                <small>@if (isset($holders[$v['holder_entity_id'] ?? '']))<a href="{{ route('law.entity', $v['holder_entity_id']) }}">{{ $holders[$v['holder_entity_id']] }}</a>، @endif @foreach ($x as $y)<bdi>{{ $y }}</bdi>، @endforeach{{ \App\Models\LegalEntityFact::GRADES[$f->provenance] }} من <time>{{ $f->from() }}</time>@if ($sources[$f->id]['url'])، <a href="{{ $sources[$f->id]['url'] }}">{{ $sources[$f->id]['label'] }}</a>@endif</small></span>
                <i style="--w:{{ $v['percentage'] ?? 0 }}%"></i><b><bdi>{{ $v['percentage'] ?? '؟' }}٪</bdi></b></li>@endforeach
            @if ($c['left'])<li class="lw-left"><span>لا نعرف مالكَه</span><i style="--w:{{ $c['left'] }}%"></i><b><bdi>{{ $c['left'] }}٪</bdi></b></li>@endif</ul>
        @if ($c['state'] === 'over')<p class="wq-say wn">مجموعُ هذه الفئة <bdi>{{ $c['total'] }}٪</bdi>، فوق المئة. راجع الحصص.</p>@endif
    @endforeach @endif
    @if ($some = array_intersect_key($rows, array_flip(array_slice($owned, 1))))<dl class="lw-d">@include('law._facts', ['rows' => $some])</dl>@endif
    @if ($may)<div class="wq-do lw-add"><a class="btn sm {{ $ownership['state'] === 'unknown' ? 'p' : 'ghost' }}" href="{{ $link('shareholder') }}">أضف مالكاً</a>@foreach (['share_capital' => 'اكتب رأسَ المال', 'beneficial_owner' => 'أضف مستفيداً نهائياً', 'related_party' => 'أضف طرفاً ذا علاقة'] as $k => $x)@if (! isset($rows[$k]))<a class="btn sm ghost" href="{{ $link($k) }}">{{ $x }}</a>@endif @endforeach</div>@endif
@endif</section>

<section class="sl-src" id="gaps" aria-labelledby="lw-gaps"><h3 id="lw-gaps">ما لا نعرفه عنه</h3>
    @if (! $bad)<p class="wq-nil">كلُّ ما يُسأل عنه مكتوبٌ بما يُسنده.</p>@endif
    @foreach (array_slice(Gaps::STATES, 0, 3) as $s => $title)@if ($some = array_filter($bad, fn ($g) => $g['state'] === $s))<h4 class="lw-h">{{ $title }}</h4>
        <ul class="lw-g">@foreach ($some as $g)<li><b>{{ $g['label'] }}</b><small>{{ $g['why'] }}</small>
            @if ($may)<span>@if ($g['key'] === 'licence' && $s !== 'unknown')<a href="#kept">راجعها</a>
                @elseif ($g['key'] === 'licence')@if ($first && hub_can(auth()->user(), 'compliance', 'a'))<a href="{{ route('m.create', ['compliance', 'companyId' => $first->id, 'kind' => LawDates::LICENCE]) }}">سجّلها</a>@endif
                @elseif (isset(EntityDesk::SAYS[$g['key']]))<a href="{{ route('law.edit', $e->id) }}#f-{{ $g['key'] }}">اكتبه</a>
                @elseif ($s === 'unknown')<a href="{{ $link($g['key']) }}">اكتبه</a>
                @else<a href="#{{ $g['key'] }}">راجعه</a>@endif
                @if ($s === 'unknown' && ($none = FactKey::noneOf($g['key'])))<a href="{{ $link($none, ['what' => $g['key']]) }}">ليس له</a>@endif</span>@endif</li>@endforeach</ul>@endif @endforeach
    @if ($also)<p class="wq-nil">ويُكتب إن وُجد: @foreach ($also as $k)<a href="{{ $link($k) }}">{{ FactKey::label($k) }}</a>{{ $loop->last ? '.' : '، ' }}@endforeach</p>@endif
    @if ($good)<p class="wq-nil">ومكتوبٌ بما يُسنده: {{ implode('، ', array_column($good, 'label')) }}.</p>@endif
    @if (! $private)<p class="wq-nil">ولا يدخل في هذا ما في الخاصّ.</p>@endif</section>

@if ($rest || ($kept && ! $isPast))
<section class="sl-src" aria-labelledby="lw-rest"><h3 id="lw-rest">بقيةُ ما كُتب عنه</h3>
    <dl class="lw-d">@include('law._facts', ['rows' => $rest])
    @if ($kept && ! $isPast)<div id="kept"><dt>السجلات والرخص</dt><dd><ul class="lw-l">@foreach (array_slice($kept, 0, 6) as $d)<li class="lw-f"><div><a href="{{ $d['url'] }}">{{ $d['title'] }}</a>@if ($x = array_filter([$d['kind'], $d['authority']]))<small>{{ implode('، ', $x) }}</small>@endif</div>
        <small><span class="bdg {{ DutyJudge::TONES[$d['state']] ?: 'g' }}">{{ DutyJudge::STATES[$d['state']] }}</span>@if ($d['deadline']) <bdi>{{ $d['deadline'] }}</bdi>@endif</small></li>@endforeach</ul>
        <a class="sub" href="{{ route('m.index', 'compliance') }}">{{ count($kept) > 6 ? 'وبقيتُها في سجل الامتثال (' . (count($kept) - 6) . ')' : 'من سجل الامتثال' }}</a></dd></div>@endif</dl></section>
@endif

@if ($course)
<section class="sl-src" aria-labelledby="lw-course"><h3 id="lw-course">ما تعاقب عليه</h3>
    <dl class="lw-d">@foreach ($course as $c)<div><dt>{{ $c['title'] }}</dt><dd><ol class="lw-l">@foreach ($c['steps'] as $s)<li class="lw-f"><div><b><bdi>{{ $s['text'] }}</bdi></b></div><small>من <bdi>{{ $s['from'] }}</bdi>@if ($s['to']) إلى <bdi>{{ $s['to'] }}</bdi>@endif، {{ $s['grade'] }}</small></li>@endforeach</ol></dd></div>@endforeach</dl></section>
@endif

@if ($after->isNotEmpty())<section class="sl-src"><h3>يبدأ لاحقاً</h3><ul class="lw-l">@foreach ($after as $f)@include('law._fact', ['f' => $f, 'src' => ['label' => null, 'url' => null, 'note' => FactKey::label($f->fact_key), 'hidden' => false], 'to' => $to($f)])@endforeach</ul></section>@endif

<form method="GET" action="{{ route('law.entity', $e->id) }}" class="sl-ask" aria-label="الملفُّ في يومٍ مضى"><label>كيف كان في يومٍ مضى؟<input class="inp mono" type="date" name="on" max="{{ today()->subDay()->toDateString() }}" value="{{ $isPast ? $day : '' }}" required></label><button class="btn">اعرضه</button></form>
