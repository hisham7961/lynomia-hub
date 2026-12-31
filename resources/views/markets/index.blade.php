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

@if ($mayWrite)
<section class="sl-next" id="add"><h3>{{ $rows ? 'سوقٌ آخر' : 'ابدأ بسوقٍ تفكّر في دخوله' }}</h3><p>تُفتح له صفحةٌ بالأسئلة التي يلزم جوابُها قبل الدخول. ما لا جوابَ له يبقى ظاهراً فيها.</p>
    <form method="POST" action="{{ route('markets.act') }}" class="sl-task">@csrf<input type="hidden" name="do" value="add"><input type="hidden" name="company" value="{{ $company }}">
        @include('markets._fields', ['was' => $was, 'm' => null])<button class="btn p">أضف السوق</button></form></section>
@endif
@endif
@endsection
