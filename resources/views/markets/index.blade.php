@extends('layouts.app')
@section('title', 'أسواقٌ ندرس دخولها')
@section('content')
@php
    use App\Support\Platform\Counted;
    $was = fn (string $f, $d = null) => old('do') === 'add' ? old($f) : $d;
@endphp
<div class="lx-head" style="--mh:var(--azure)"><span class="lx-ico" aria-hidden="true">🧭</span><div><h2>أسواقٌ ندرس دخولها</h2><p>لكلِّ سوقٍ ورقةٌ تبدأ بما لا نعرفه، ثم ما نفترضه، ثم ما نعرفه بمصدره</p></div><div class="spacer"></div>
    <a class="btn" href="{{ route('market.index', $company ? ['company' => $company] : []) }}">السوق والمنافسون</a></div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ لها «السوق والمنافسون» بعد. يُفعَّل لكلِّ شركةٍ من مركز القدرات.' : 'لم تُفعَّل متابعةُ السوق لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@include('strategy._company', ['to' => 'markets.index'])
@foreach ($rows as $m)
<section class="sl-why"><header><h3><a href="{{ route('markets.show', $m['id']) }}">{{ $m['name'] }}</a></h3>
        <b>{{ $m['state'] === 'aside' ? 'تركناه' : ($m['paper'] === null ? 'بلا ورقة' : ($m['paper']['verdict'] === null ? 'ورقتُه تنتظر قراراً' : $m['paper']['verdict_label'])) }}</b></header>
    <p class="sub">{{ implode('، ', array_filter([$m['country'], $m['buyers_label']])) }}.@if ($m['state'] === 'aside') تُرك في <bdi>{{ $m['state_on'] }}</bdi>: {{ $m['state_why'] }}@elseif ($m['paper'] && $m['paper']['verdict'] !== 'go' && $m['paper']['moved']) تغيّر ما نعرفه بعد كتابة ورقته.@endif</p>
    @if ($m['state'] === 'open')@include('markets._tally', ['n' => $m['tally'], 'said' => $m['said']])@endif</section>
@endforeach
@if ($more)<p class="wq-nil">وبقي {{ Counted::of($more, 'market') }} غير معروض.</p>@endif
@if (! $rows && ! $mayWrite)@include('partials.empty', ['text' => 'لا سوقَ تدرسه هذه الشركة بعد.'])@endif

@if ($places['new'] || $places['refused'])<section class="sl-src wq-fn" id="places" aria-labelledby="mk-pl"><h3 id="mk-pl">بلادٌ قد تُدرس</h3><p class="sub">ممّا سُجّل وقُرئ، كلُّ سببٍ بمصدره ويومه. ليست توصية.</p>
@foreach ($errors->get('why') as $e)<p class="sl-note bad">{{ $e }}</p>@endforeach
@foreach ($places['new'] as $p)<article class="sq"><p><b>{{ $p['name'] }}</b></p>@if ($p['again'])<p class="sub">{{ $p['again'] }}</p>@endif<ul class="wq-acted">@foreach ($p['reasons'] as $x)<li><span>{{ $x['said'] }}</span><small>@if ($x['url'])<a href="{{ $x['url'] }}" rel="noopener noreferrer nofollow" target="_blank">{{ $x['source'] }}</a>@else{{ $x['source'] }}@endif، <bdi>{{ $x['on'] }}</bdi></small></li>@endforeach</ul>
    @if ($mayWrite)<div class="wq-do"><form method="POST" action="{{ route('markets.act') }}">@csrf<input type="hidden" name="do" value="add"><input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="name" value="{{ $p['name'] }}"><input type="hidden" name="country" value="{{ $p['name'] }}"><button class="btn">ندرسه</button></form>
        <details class="wq-more"><summary>لا يناسبنا</summary><form method="POST" action="{{ route('markets.act') }}" class="wq-invite">@csrf<input type="hidden" name="do" value="unfit"><input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="country_code" value="{{ $p['country'] }}"><input type="hidden" name="seen" value="{{ $p['print'] }}"><label class="wide">لماذا؟<input class="inp" name="why" maxlength="500" required></label><button class="btn">احفظ</button></form></details></div>@endif</article>@endforeach
@if ($places['refused'])<details class="sl-table"><summary>ما قيل إنه لا يناسبنا ({{ count($places['refused']) }})</summary><ul class="wq-acted">@foreach ($places['refused'] as $x)<li><span>{{ $x['name'] }}: {{ $x['why'] }}</span><small>{{ $x['by'] }}، <bdi>{{ $x['on'] }}</bdi></small></li>@endforeach</ul></details>@endif</section>@endif

@if ($mayWrite)
<section class="sl-next" id="add"><h3>{{ $rows ? 'سوقٌ آخر' : 'ابدأ بسوقٍ تفكّر في دخوله' }}</h3><p>تُفتح له صفحةٌ بالأسئلة التي يلزم جوابُها قبل الدخول. ما لا جوابَ له يبقى ظاهراً فيها.</p>
    <form method="POST" action="{{ route('markets.act') }}" class="sl-task">@csrf<input type="hidden" name="do" value="add"><input type="hidden" name="company" value="{{ $company }}">
        @include('markets._fields', ['was' => $was, 'm' => null])<button class="btn p">أضف السوق</button></form></section>
@endif
@endif
@endsection
