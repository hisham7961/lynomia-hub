@extends('layouts.app')
@section('title', 'سوق ' . $market['name'])
@section('content')
@php
    use App\Support\Insights\Strategy\Entry\EntryBook;
    use App\Support\Platform\Counted;
    $m = $market; $p = $paper; $post = route('markets.act'); $writes = $mayWrite && $m['state'] === 'open';
    $row = ['m' => $m, 'post' => $post, 'writes' => $writes, 'mayTask' => $mayTask];
    $was = fn (string $do) => fn (string $f, $d = null) => old('do') === $do ? old($f) : $d;
    $parted = ['unknown' => ['ما لا نعرفه', 'ما بقي بلا جواب، أو قدُم جوابُه، أو اختلف فيه مصدران.'], 'assumed' => ['ما نفترضه', 'لم يأتِ من مصدر. يبقى مفترضاً حتى يُكتب ما يؤكده أو ينفيه.'], 'known' => ['ما نعرفه', 'بمصدره ويومه ومن كتبه.']];
@endphp
<div class="lx-head" style="--mh:var(--azure)"><span class="lx-ico" aria-hidden="true">🧭</span><div><h2>{{ $m['name'] }}</h2><p>{{ implode('، ', array_filter([$m['country'], $m['buyers_label']])) }}{{ $m['about'] ? '. ' . $m['about'] : '' }}</p></div><div class="spacer"></div>
    <a class="btn" href="{{ route('markets.index', ['company' => $m['company_id']]) }}">كل الأسواق</a></div>
@if ($m['state'] === 'aside')<div class="wq-say wn"><b>تركه {{ $m['state_by'] }} في <bdi>{{ $m['state_on'] }}</bdi>:</b> {{ $m['state_why'] }}</div>@endif

<section class="sl-change" aria-labelledby="mk-now"><h3 id="mk-now">قبل أن ندخل</h3>
    <p class="sl-fig">{{ $tally['unknown'] ? 'لا نعرف ' . $tally['unknown'] : ($tally['assumed'] ? 'نفترض ' . $tally['assumed'] : 'نعرفها كلَّها') }} <small>من {{ Counted::of(array_sum($tally), 'question') }}</small></p>
    @include('markets._tally', ['n' => $tally])
    <p class="sub"><a href="#paper">{{ $p === null ? 'لم تُكتب ورقةُ الدخول بعد' : ($p['verdict'] === null ? "ورقةُ الدخول، النسخة {$p['version']}، تنتظر قراراً" : "قُرّر في النسخة {$p['version']}: {$p['verdict_label']}") }}</a></p></section>

@foreach ($parted as $k => [$title, $what])@if ($parts[$k])<section class="sl-why" aria-labelledby="mk-{{ $k }}"><header><h3 id="mk-{{ $k }}">{{ $title }}</h3></header><p class="sub">{{ $what }}</p>
    @foreach ($parts[$k] as $q)@include('markets._question', ['q' => $q] + $row)@endforeach</section>@endif @endforeach

@if ($rivals)<section class="sl-src" aria-labelledby="mk-riv"><h3 id="mk-riv">من نعرف أنه يبيع هناك</h3><p class="sub">من سجل المنافسين. لا يُجيب وحدَه عن سؤال، ويُعين من يكتب الجواب.</p><ul class="wq-acted">@foreach ($rivals as $c)
    <li><span><a href="{{ route('market.rival', ['id' => $c['id'], 'company' => $m['company_id']]) }}">{{ $c['name'] }}</a></span><small>@forelse (array_slice($c['items'], 0, 3) as $i){{ $i['name'] }}@if ($i['price']) <bdi>{{ $i['price'] }}</bdi> في <bdi>{{ $i['seen_on'] }}</bdi>@endif{{ $loop->last ? '' : '، ' }}@empty لا صنفَ مسجلاً له هناك@endforelse @if (count($c['items']) > 3)، وغيرُها {{ Counted::of(count($c['items']) - 3, 'item') }}@endif</small></li>@endforeach</ul></section>@endif

@if ($official)@include('markets._official', ['o' => $official] + $row)@endif

@if ($extras)@include('markets._gaps')@include('markets._partners')@endif

<section class="sl-src" id="paper"><h3>ورقةُ الدخول</h3>
@if ($p === null)<p class="wq-nil">لم تُكتب بعد. تقول بماذا ندخل، وما يُحسم قبل ذلك، ومتى نتوقف.</p>
@else
    <p class="sub">النسخة {{ $p['version'] }}، كتبها {{ $p['by'] }} في <bdi>{{ $p['on'] }}</bdi>. يومَها: {{ $p['stood_said'] }}</p>
    @if ($p['verdict'])<p class="wq-say {{ $p['verdict'] === 'go' ? 'ok' : 'wn' }}"><b>{{ $p['verdict_label'] }}.</b> قرّره {{ $p['decided_by'] }} في <bdi>{{ $p['decided_on'] }}</bdi>.@if ($p['decision']) <a href="{{ $p['decision']['url'] }}">سجلُّ القرار</a>@endif</p>@endif
    @if ($p['moved'] && $p['verdict'] !== 'go')<p class="wq-say wn">تغيّر بعدها: {{ implode('، ', $p['moved']) }}. @if ($p['verdict'] === null)القرارُ يُبنى على نسخةٍ جديدة منها.@endif</p>@endif
    @include('markets._paper', ['p' => $p])
@endif
@if ($writes)<details class="wq-more" @if (old('do') === 'paper') open @endif><summary>{{ $p === null ? 'اكتب الورقة' : 'اكتب نسخةً جديدة' }}</summary>@include('markets._write', ['was' => $was('paper')])</details>@endif
</section>

@if ($p !== null && $p['verdict'] === null && ! $p['moved'] && $m['state'] === 'open')<section class="sl-next" id="decide"><h3>القرار</h3>
@if (! $verdicts)<p>يقرّره من يضيف في سجل القرارات. ودخولُ السوق لمن يحمل رايةَ الاعتماد ولم يكتب هذه النسخة.</p>
@else
    <p>يُحفظ في سجل القرارات، ومعه ما لا نعرفه اليوم.@if (isset($verdicts['go']) && ! $p['blocks'] && ! $confirmed) «ندخل» يطلب تأكيدَ هويتك: <a href="{{ route('stepup.show', ['next' => route('markets.show', $m['id'], false)]) }}">أكّدها أولاً</a> حتى لا تعيد الكتابة.@endif</p>
    @if (isset($verdicts['go']) && $p['blocks'])<p class="sl-note">لا يُكتب «ندخل» بعد. {{ implode('. ', $p['blocks']) }}.</p>@elseif (! isset($verdicts['go']))<p class="sl-note">«ندخل» لمن يحمل رايةَ الاعتماد ولم يكتب هذه النسخة.</p>@endif
    <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="decide"><input type="hidden" name="market" value="{{ $m['id'] }}"><input type="hidden" name="seen" value="{{ $seen }}">@php $d = $was('decide'); @endphp
        <label>القرار<select class="inp" name="verdict" required><option value="">اختر</option>@foreach ($verdicts as $k => $n)<option value="{{ $k }}" @selected($d('verdict') === $k) @disabled($k === 'go' && $p['blocks'])>{{ $n }}</option>@endforeach</select></label>
        <label>موعدُ تنفيذه أو العودةِ إليه<input class="inp mono" type="date" name="due" min="{{ today()->addDay()->toDateString() }}" value="{{ $d('due') }}"></label>
        <label class="wide">لماذا؟<textarea class="inp" name="why" rows="2" maxlength="2000" required>{{ $d('why') }}</textarea></label>
        <button class="btn p">سجّل القرار</button></form>
@endif</section>@endif

@if ($older || $withdrawn)<section class="sl-src" aria-labelledby="mk-old"><h3 id="mk-old">ما سبق</h3>
    @foreach ($older as $o)<details class="sl-table"><summary>النسخة {{ $o['version'] }}، <bdi>{{ $o['on'] }}</bdi>: {{ $o['verdict'] === null ? 'لم يُقرَّر فيها' : $o['verdict_label'] }}</summary><p class="sub">كتبها {{ $o['by'] }}. يومَها: {{ $o['stood_said'] }}@if ($o['decision']) <a href="{{ $o['decision']['url'] }}">سجلُّ القرار</a>@endif</p>@include('markets._paper', ['p' => $o])</details>@endforeach
    @if ($withdrawn)<details class="sl-table"><summary>أجوبةٌ سُحبت ({{ count($withdrawn) }})</summary><ul class="wq-acted">@foreach ($withdrawn as $f)<li><span>{{ $f['ask'] }} <s>{{ $f['said'] }}</s></span><small>سحبه {{ $f['withdrawn_by'] }} في <bdi>{{ $f['withdrawn_on'] }}</bdi>: {{ $f['why'] }}</small></li>@endforeach</ul></details>@endif</section>@endif

@if ($mayWrite)<section class="sl-src" id="edit"><h3>تعريفُ السوق</h3>@php $e = $was('edit'); @endphp
    <details class="wq-more" @if (old('do') === 'edit') open @endif><summary>عدّله</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="edit"><input type="hidden" name="market" value="{{ $m['id'] }}">@include('markets._fields', ['was' => $e, 'm' => $m])<button class="btn p">احفظ</button></form></details>
    @if ($m['state'] === 'open')<details class="wq-more" @if (old('do') === 'aside') open @endif><summary>اتركه</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="aside"><input type="hidden" name="market" value="{{ $m['id'] }}">
        <label class="wide">لماذا نتركه؟<input class="inp" name="why" maxlength="300" required value="{{ $was('aside')('why') }}"></label><button class="btn">اترك السوق</button></form></details>
    @else<form method="POST" action="{{ $post }}" class="wq-do">@csrf<input type="hidden" name="do" value="open"><input type="hidden" name="market" value="{{ $m['id'] }}"><button class="btn">أعد فتحَه</button></form>@endif</section>@endif
@endsection
