@extends('layouts.app')
@section('title', $f['name'])
@section('content')
@php
    $is = \App\Models\Connect\ConnectImport::class; $level = \App\Support\Connect\Files\Looks::class;
    $n = fn (int $many) => number_format($many); $money = fn (?string $v) => \App\Support\Money\Money::group($v);
    $who = fn (array $one) => new \Illuminate\Support\HtmlString('<bdi dir="ltr">' . $one['at']->format('Y-m-d H:i') . '</bdi>' . ($one['by'] ? '، ' . e($one['by']) : ''));
    $waits = $f['state'] === $is::LOOKED;
    // ما أُكّد يعود مؤكَّداً ما دام عمّا يُعرض الآن نفسِه
    $ticked = ($old['digest'] ?? null) === $f['digest'] ? (array) ($old['acknowledged'] ?? []) : [];
    $isAsked = isset($f['findings'][$level::ASKS]);
    // ما يمنعه شيءٌ ليس «ما سيدخل»
    $enters = $waits && $f['may']['take'];
@endphp
<div class="lx-head" style="--mh:var(--petrol)"><span class="lx-ico" aria-hidden="true">📥</span><div><h2><bdi>{{ $f['name'] }}</bdi></h2><p>{{ $f['source'] }}، {{ $f['kind'] ?? $f['format'] }}</p></div>
    <div class="spacer"></div>@if ($source)@include('sources.files._link', ['sources' => [(string) $source->id => $source->name]])@endif</div>
<div id="f-now" @if ($f['is_at_work']) hx-get="{{ route('sources.files.show', $f['id']) }}" hx-trigger="every 4s" hx-select="#f-now" hx-swap="outerHTML" @endif>
<section class="sl-src" aria-labelledby="sf-h"><h3 id="sf-h">الحالة: <span class="bdg {{ $f['tone'] }}">{{ $f['said'] }}</span></h3>
    @if ($f['is_at_work'])<p class="sl-note" role="status">@if ($f['state'] === $is::LOOKING)يجري فحص الملف.@elseif ($f['state'] === $is::TAKING)يجري إدخال الملف.@if ($f['rows']['read'] > 0 && $f['seen']) وصل إلى السطر {{ $n($f['rows']['read']) }} من {{ $n($f['seen']['read']) }}.@endif @else يجري استرجاع ما جاء به الملف. أُزيل حتى الآن: {{ $n($f['rows']['gone']) }}.@endif
        يمكنك مغادرة الصفحة، فالعمل يكتمل وحده. <a href="{{ route('sources.files.show', $f['id']) }}">تحديث</a></p>@endif
    @if ($f['why'])<p class="sl-note @if ($f['state'] !== $is::LET_GO) bad @endif">{{ $f['why'] }}@if ($f['stopped_at']) توقفت القراءة عند السطر {{ $n($f['stopped_at']) }}.@endif</p>@endif
    @if ($f['is_late'] && ! $f['is_at_work'])<p class="sl-note bad">انتهت مدة حفظ هذا الملف، وسيُحذف خلال دقائق. أحضره مرة أخرى إن احتجت إليه.</p>@endif
    @unless ($f['may_read'])<p class="sl-note">يمكنك معرفة أن هذا الملف أُحضر، ولا يمكنك رؤية ما فيه.</p>@endunless
    <dl>
        @if ($f['kind'])<div><dt>ما يحتويه</dt><dd>{{ $f['kind'] }}، {{ $f['format'] }}</dd></div>@endif
        @if ($f['from'])<div><dt>الأيام</dt><dd>من <bdi dir="ltr">{{ $f['from'] }}</bdi> إلى <bdi dir="ltr">{{ $f['to'] }}</bdi></dd></div>@endif
        @if ($f['account'])<div><dt>الحساب</dt><dd>ينتهي بـ <bdi dir="ltr">{{ $f['account'] }}</bdi></dd></div>@endif
        <div><dt>أُحضر</dt><dd>{{ $who($f['brought']) }}</dd></div>
        @if ($f['taken'])<div><dt>أُدخل</dt><dd>{{ $who($f['taken']) }}@if ($f['because'])<br>السبب: {{ $f['because'] }}@endif</dd></div>@endif
        @if ($f['undone'])<div><dt>استُرجع</dt><dd>{{ $who($f['undone']) }}@if ($f['undone_because'])<br>السبب: {{ $f['undone_because'] }}@endif</dd></div>@endif
        @if ($f['file_gone_at'])<div><dt>الملف نفسه</dt><dd>حُذف في <bdi dir="ltr">{{ $f['file_gone_at']->format('Y-m-d H:i') }}</bdi>، وبقي ما أُدخل منه وسجله.</dd></div>@endif
    </dl>
</section>

@if ($f['findings'])
<section class="tc-form" id="f-acknowledged" aria-labelledby="sf-f"><h3 id="sf-f">ملاحظات على الملف</h3>
    @include('sources.files._errors', ['of' => 'acknowledged'])
    @foreach ($f['findings'] as $what => $group)<h4 class="dfr-h4"><span class="bdg {{ [$level::STOPS => 'bad', $level::ASKS => 'wn', $level::SAYS => 'i'][$what] }}">{{ $group['label'] }}</span></h4>
    <ul class="rc-list">@foreach ($group['all'] as $code => $said)<li><div>@if ($what === $level::ASKS && $f['may']['take'])<label class="chk"><input type="checkbox" name="acknowledged[]" value="{{ $code }}" form="f-take" required @checked(in_array($code, $ticked, true))><span>@foreach ($said as $one){{ $one }}@unless ($loop->last)<br>@endunless @endforeach</span></label>
        @else @foreach ($said as $one){{ $one }}@unless ($loop->last)<br>@endunless @endforeach @endif</div></li>@endforeach</ul>@endforeach
</section>
@endif

@if ($f['accounts'])
<section class="sl-src" id="f-account" aria-labelledby="sf-a"><h3 id="sf-a">الحساب المقصود</h3>
    @include('sources.files._errors', ['of' => 'account'])
    <form method="POST" action="{{ route('sources.files.look', $f['id']) }}">@csrf<ul class="rc-list">@foreach ($f['accounts'] as $one)<li><div><b>@if ($one['hint'])حساب ينتهي بـ <bdi dir="ltr">{{ $one['hint'] }}</bdi>@else حساب بلا رقم @endif</b>@if ($one['currency'])<small>{{ $one['currency'] }}</small>@endif</div>
        @if ($one['account'] !== null)<div class="rc-acts">@if ($one['account'] === $f['account_is'])<span class="bdg ok">المختار</span>@else<button class="btn sm" name="account" value="{{ $one['account'] }}">اختر هذا الحساب</button>@endif</div>@endif</li>@endforeach</ul></form>
</section>
@endif

@if ($f['needs_columns'] || $f['columns'])
<section class="sl-next" aria-labelledby="sf-l"><h3 id="sf-l">كيف يُقرأ الجدول</h3>
    @if (! $f['columns'])<p>لم يُعرف ما تمثله الأسطر. اختره ثم اقرأ الجدول.</p>@endif
    <form method="POST" action="{{ route('sources.files.look', $f['id']) }}" class="sl-task">@csrf
        <label for="f-kind">ما يمثله السطر <select class="inp" id="f-kind" name="kind" required><option value="">اختر</option>@foreach ($kinds as $group => $its)<optgroup label="{{ $group }}">@foreach ($its as $k => $name)<option value="{{ $k }}" @selected($f['at']['kind'] === $k)>{{ $name }}</option>@endforeach</optgroup>@endforeach</select></label>
        @if ($f['at']['has_lines'])<label>سطر أسماء الأعمدة <input class="inp" id="f-headings_at" type="number" name="headings_at" min="1" max="1000" value="{{ $f['at']['headings_at'] }}"></label>@endif
        @if ($f['at']['has_sheets'])<label>رقم الورقة <input class="inp" id="f-sheet" type="number" name="sheet" min="1" max="200" value="{{ $f['at']['sheet'] }}"></label>@endif
        <button class="btn">اقرأه هكذا</button>
        @include('sources.files._errors', ['of' => $f['columns'] ? ['kind', 'headings_at', 'sheet'] : ['kind', 'headings_at', 'sheet', 'columns']])
    </form>
</section>
@if ($f['columns'])@include('sources.files._columns', ['c' => $f['columns']])@endif
@elseif ($f['asked'])
<section class="sl-next" id="f-given" aria-labelledby="sf-g"><h3 id="sf-g">ما لا يذكره الجدول</h3>
    @include('sources.files._errors', ['of' => ['given', 'given.*']])
    <form method="POST" action="{{ route('sources.files.look', $f['id']) }}" class="sl-task">@csrf @include('sources.files._given', ['asked' => $f['asked']])<button class="btn p">افحص الملف به</button></form>
</section>
@endif

@php
    $read = $f['is_statement'] ? 'حركات وأرصدة مقروءة' : 'أسطر مقروءة';
    $counts = $waits && $f['seen'] ? [$read => $f['seen']['read'], 'جديدة' => $f['seen']['fresh'], 'موجودة من قبل' => $f['seen']['there'], 'متروكة' => $f['seen']['refused']]
        : [$read => $f['rows']['read']] + array_filter(['جديدة' => $f['rows']['fresh'], 'تغيّرت' => $f['rows']['changed'], 'موجودة من قبل' => $f['rows']['same'], 'أقدم من الموجود' => $f['rows']['older'], 'متروكة' => $f['rows']['refused'], 'أُزيلت' => $f['rows']['gone']]);
@endphp
@if (($waits && $f['seen']) || (! $waits && $f['rows']['read'] > 0))
<section class="sl-change" aria-labelledby="sf-n"><h3 id="sf-n">{{ $enters ? 'ما سيدخل' : 'ما في الملف' }}</h3>
    <dl class="sl-counts">@foreach ($counts as $what => $many)<div><dt>{{ $what }}</dt><dd>{{ $n($many) }}</dd></div>@endforeach</dl>
    @if ($f['may']['explain'] && ! $f['columns'] && ! $f['needs_columns'])<p class="rc-acts"><a class="btn ghost sm" href="{{ route('sources.files.show', ['file' => $f['id'], 'columns' => 1]) }}#f-columns">راجع معنى الأعمدة</a></p>@endif</section>
@endif

@if ($f['statements'])
<section class="rc-group" aria-labelledby="sf-s"><h3 id="sf-s">الكشوف في الملف</h3>
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">الكشوف في الملف وأرصدتها</caption>
    <thead><tr><th scope="col">الكشف</th><th scope="col">الأيام</th><th scope="col">الرصيد الافتتاحي</th><th scope="col">الحركات</th><th scope="col">الرصيد الختامي</th><th scope="col">التحقق</th></tr></thead>
    <tbody>@foreach ($f['statements'] as $s)<tr><th scope="row"><bdi>{{ $s['statement'] ?? $loop->iteration }}</bdi></th>
        <td><span>@if ($s['from'])<bdi dir="ltr">{{ $s['from'] }}</bdi><br>إلى <bdi dir="ltr">{{ $s['to'] }}</bdi>@else—@endif</span></td>
        <td><span>@if ($s['opening'])<bdi dir="ltr">{{ $money($s['opening']['amount']) }}</bdi> {{ $s['currency'] }}@else—@endif</span></td>
        <td><span>{{ $n($s['booked']) }}@if ($s['pending'])<br><small>معلّقة: {{ $n($s['pending']) }}</small>@endif</span></td>
        <td><span>@if ($s['closing'])<bdi dir="ltr">{{ $money($s['closing']['amount']) }}</bdi> {{ $s['currency'] }}@else—@endif</span></td>
        <td>@if ($s['fits'] === null)<span class="bdg">لم يُتحقق منه</span>@elseif ($s['fits'])<span class="bdg ok">الأرصدة متطابقة</span>@else<span class="bdg bad">الأرصدة غير متطابقة</span>@endif</td></tr>@endforeach</tbody></table></div>
</section>
@endif

@if ($f['sample'] && $f['sample']['rows'])
<section class="rc-group" aria-labelledby="sf-r"><h3 id="sf-r">أول الأسطر كما {{ $enters ? 'ستدخل' : 'تُقرأ' }}</h3>
<p class="rz-note">لا تظهر أسماء الأشخاص هنا أبداً. ونص البنك يحتاج إلى صلاحية خاصة.</p>
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">أول أسطر الملف</caption>
    <thead><tr><th scope="col">السطر</th>@foreach ($f['sample']['columns'] as $c)<th scope="col">{{ $c['label'] }}</th>@endforeach</tr></thead>
    <tbody>@foreach ($f['sample']['rows'] as $row)<tr><th scope="row">{{ $row['line'] }}</th>@foreach ($f['sample']['columns'] as $key => $c)<td>@if (! array_key_exists($key, $row['values']))—@elseif ($row['values'][$key] === null)<span class="bdg">محجوب</span>@else<bdi @if ($c['is_figure']) dir="ltr" @endif>{{ $row['values'][$key] }}</bdi>@endif</td>@endforeach</tr>@endforeach</tbody></table></div>
</section>
@endif

@if ($f['seen'] && $f['seen']['lines'])
<section class="rc-group" aria-labelledby="sf-x"><h3 id="sf-x">أسطر متروكة</h3>
@if ($f['seen']['refused'] > count($f['seen']['lines']))<p class="rz-note">أول {{ count($f['seen']['lines']) }} من {{ $n($f['seen']['refused']) }}.</p>@endif
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">الأسطر المتروكة وسبب كل منها</caption>
    <thead><tr><th scope="col">السطر</th><th scope="col">الموضع</th><th scope="col">السبب</th></tr></thead>
    <tbody>@foreach ($f['seen']['lines'] as $one)<tr><th scope="row">{{ $n($one['line']) }}</th><td>{{ $one['field'] ?? '—' }}</td><td>{{ $one['why'] }}</td></tr>@endforeach</tbody></table></div>
</section>
@endif

@if ($f['may']['take'] || $f['may']['let_go'])
<section class="sl-next" id="f-file" aria-labelledby="sf-d"><h3 id="sf-d">{{ $f['may']['take'] ? 'إدخال الملف' : 'ترك الملف' }}</h3>
    @if ($f['kept_until'] && ! $f['is_late'])<p>إن لم يُدخله أحد حُذف في <bdi dir="ltr">{{ $f['kept_until']->format('H:i') }}</bdi>.</p>@endif
    @include('sources.files._errors', ['of' => ['because', 'digest', 'file']])
    <div class="sl-task">
    @if ($f['may']['take'])<form method="POST" action="{{ route('sources.files.take', $f['id']) }}" id="f-take" class="sl-task wide">@csrf<input type="hidden" name="digest" value="{{ $f['digest'] }}">
        @if ($isAsked)<label class="wide">سبب الإدخال رغم ما <a href="#f-acknowledged">يحتاج إلى تأكيدك</a> <input class="inp" id="f-because" name="because" value="{{ old('because') }}" maxlength="500" required></label>@endif
        <button class="btn p">{{ $waits ? 'أدخل الملف' : 'تابع الإدخال' }}</button></form>@endif
    @if ($f['may']['let_go'])<form method="POST" action="{{ route('sources.files.destroy', $f['id']) }}" @if ($waits) data-confirm="ترك «{{ $f['name'] }}» بلا إدخال وحذفه من هنا؟" @endif>@csrf @method('DELETE')<button class="btn ghost">اتركه ولا تُدخله</button></form>@endif
    </div>
</section>
@endif

@if ($u = $f['undo'])
@php
    $line = fn (int $many) => \App\Support\Platform\Counted::of($many, $u['what']);
    $isOne = $u['many'] === 1;
    $more = fn (array $way) => $way['sure'] ? 'ويُزال معه مما لا خلاف فيه: ' . $line($way['sure']) . '.' : 'وليس فيه غير ما يشبه ما في هذا الملف.';
    $named = collect($u['named'])->map(fn ($one) => '«' . $one['name'] . '»')->implode(' و');
    $asks = match (true) {
        $isOne => 'استرجاع هذا الملف ومعه ' . collect($u['ways'][0]['files'])->map(fn ($one) => '«' . $one['name'] . '»')->implode(' و') . '؟ ' . $more($u['ways'][0]),
        $u['ways'] !== [] => 'استرجاع هذا الملف ومعه ما اخترته، بكل ما فيه؟',
        $named !== '' => 'متابعة الاسترجاع؟ يُزال ما بقي من هذا الملف، ومعه ' . $named . '.',
        default => 'استرجاع «' . $f['name'] . '»؟',
    };
@endphp
<section class="sl-next" aria-labelledby="sf-u"><h3 id="sf-u">استرجاع الملف</h3>
    <p>يُزال كل ما كان هذا الملف أول من جاء به. ويبقى ما يذكره ملف آخر، وما تغيّر بسببه فقط.</p>
    @if ($u['begun'])<p>بدأ الاسترجاع ولم يكتمل. إن تابعته أُزيل ما بقي{{ $u['rows'] ? ': ' . $line($u['rows']) : '' }}{{ $named === '' ? '.' : '، من هذا الملف ومن:' }}</p>
    @if ($u['named'])<ul class="sl-with">@foreach ($u['named'] as $id => $one)@include('sources.files._named')@endforeach</ul><p>ليعود ما في هذه الملفات يجب إحضارها مرة أخرى.</p>@endif @endif
    @if ($u['closed'])<p>من ذلك في فترة أُقفلت دفاترها حتى <bdi dir="ltr">{{ $u['through'] }}</bdi>: {{ $line($u['closed']) }}. لا يمنع هذا الاسترجاع ولا يغيّر القيود، ويُكتب في سجل التدقيق.</p>@endif
    @if ($u['ways'])<p>في ملفات أخرى حركات تشبه ما في هذا الملف، ولا يُعرف أيها المقصودة، {{ $isOne ? 'فلا يُسترجع إلا معها:' : 'فلا يُسترجع وحده. اختر ما يُسترجع معه، وأي اختيار مما يلي يكفي.' }}</p>@endif
    @if ($isOne)<ul class="sl-with">@foreach ($u['ways'][0]['files'] as $id => $one)@include('sources.files._named')@endforeach</ul>
    <p>{{ $more($u['ways'][0]) }}@if ($u['ways'][0]['closed']) في الفترة المقفلة منه: {{ $line($u['ways'][0]['closed']) }}.@endif</p>@endif
    <details class="sl-no" @if ($errors->has('why') || $u['many'] > 1) open @endif><summary class="btn ghost">{{ $u['ways'] ? 'استرجعه مع غيره' : ($u['begun'] ? 'تابع الاسترجاع' : 'استرجع ما جاء به') }}</summary>
        <form method="POST" action="{{ route('sources.files.undo', $f['id']) }}" data-confirm="{{ $asks }}">@csrf
        @if ($isOne)<input type="hidden" name="with[]" value="{{ $u['ways'][0]['value'] }}">
        @elseif ($u['ways'])<fieldset class="sl-ways"><legend>ما يُسترجع معه</legend>@foreach ($u['ways'] as $way)<label><input type="radio" name="with[]" value="{{ $way['value'] }}" required @checked(in_array($way['value'], (array) old('with'), true))><span>@if (count($way['files']) > 1 && $way['stays'])<b>يبقى <bdi>{{ implode('، ', $way['stays']) }}</bdi></b>، ويُسترجع:<br>@endif @foreach ($way['files'] as $one)<bdi>{{ $one['name'] }}</bdi>@if ($one['at'])، أُدخل <bdi dir="ltr">{{ $one['at']->format('Y-m-d H:i') }}</bdi>@endif<br>@endforeach<small>{{ $more($way) }}@if ($way['closed']) في الفترة المقفلة منه: {{ $line($way['closed']) }}.@endif</small></span></label>@endforeach</fieldset>
        @if ($u['pages'] > 1 || $u['is_cut'])<div class="sl-more"><span>{{ $u['pages'] > 1 ? 'الاختيارات ' . $n($u['many']) . '، والأقل ملفات أولاً. هذه الصفحة ' . $n($u['at']) . ' من ' . $n($u['pages']) . '.' : '' }}@if ($u['is_cut']) الطرق أكثر من أن تُعرض كلها. لكل ملف هنا اختيار واحد على الأقل يبقى فيه.@endif</span>
            @if ($u['at'] > 1)<a class="btn ghost sm" href="{{ route('sources.files.show', ['file' => $f['id'], 'ways' => $u['at'] - 1]) }}#sf-u">السابقة</a>@endif
            @if ($u['at'] < $u['pages'])<a class="btn ghost sm" href="{{ route('sources.files.show', ['file' => $f['id'], 'ways' => $u['at'] + 1]) }}#sf-u">بقية الاختيارات</a>@endif</div>@endif @endif
        @if ($u['ways'])<p class="sl-goes">ما يُسترجع معه يذهب كله. وليعود ما فيه يجب إحضاره مرة أخرى.</p>@endif
        <label>السبب <input class="inp" id="f-why" name="why" value="{{ old('why') }}" maxlength="500" required></label><button class="btn danger">{{ $u['ways'] ? 'استرجع الملفات معاً' : ($u['begun'] ? 'أكمل الاسترجاع' : 'استرجع الملف') }}</button></form></details>
    @include('sources.files._errors', ['of' => 'why'])
</section>
@endif
</div>
@endsection
