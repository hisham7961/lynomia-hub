@extends('layouts.app')
@section('title', 'صفحاتٌ نراقبها')
@section('content')
@php
    use App\Support\Platform\Counted;
    $post = route('market.pages.act'); $every = ['day' => 'كلَّ يوم', 'week' => 'كلَّ أسبوع'];
@endphp
<div class="lx-head" style="--mh:var(--azure)"><span class="lx-ico" aria-hidden="true">👁️</span><div><h2>صفحاتٌ نراقبها</h2><p>تُقرأ كلُّ صفحةٍ في موعدها، وتُخبَر بما تغيّر فيها</p></div><div class="spacer"></div>
    <a class="btn" href="{{ route('market.index', $company ? ['company' => $company] : []) }}">السوق والمنافسون</a></div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ لها «السوق والمنافسون» بعد. يُفعَّل لكلِّ شركةٍ من مركز القدرات.' : 'لم تُفعَّل متابعةُ السوق لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@include('strategy._company', ['to' => 'market.pages'])
@if ($pages)
<section class="sl-why" style="overflow-wrap:anywhere" aria-labelledby="wp-new"><header><h3 id="wp-new">ما تغيّر ولم يُقرأ</h3></header>
    @if (! $sees && $waiting)<p class="sl-note">نصُّ ما تغيّر محجوبٌ عن دورك، لأن أسعارَ المنافسين محجوبةٌ عنه.</p>@endif
    @if ($waiting)<ol class="wq-notes">@foreach ($waiting as $p)@php $d = \Illuminate\Support\Carbon::parse($p['news'][0]['seen_on']); @endphp
        <li class="soon"><time datetime="{{ $p['news'][0]['seen_on'] }}"><b>{{ $d->day }}</b>{{ $d->translatedFormat('F') }}<small class="mono">{{ $p['news'][0]['seen_on'] }}</small></time>
            <div><a href="{{ $p['url'] }}" rel="noopener noreferrer nofollow" target="_blank">{{ $p['name'] }}</a>
                @foreach ($p['news'] as $c)<p>@if (! $loop->first)وفي <bdi>{{ $c['seen_on'] }}</bdi>: @endif{{ $c['said'] }}</p>
                @foreach ($c['was'] as $l)<p>كان: <q>{{ $l }}</q></p>@endforeach
                @foreach ($c['added'] as $l)<p>{{ $c['was'] ? 'صار: ' : '' }}<q>{{ $l }}</q></p>@endforeach
                @if ($c['more'] && $c['added'])<p>وجدّ غيرُها {{ Counted::of($c['more'], 'line') }}.</p>@endif @endforeach
                @if ($p['earlier'])<p>وقبلها {{ Counted::of($p['earlier'], 'change') }} لا نصَّ لها هنا.</p>@endif
                @foreach ($p['items'] as $i)<p>رأينا فيها سعرَ «{{ $i['name'] }}» <bdi>{{ $i['price'] }}</bdi> في <bdi>{{ $i['seen_on'] }}</bdi>. <a href="{{ route('market.rival', ['id' => $i['rival_id'], 'company' => $company]) }}#i-{{ $i['id'] }}">سجّل سعرَه اليوم</a></p>@endforeach
                @if ($mayWrite)<form method="POST" action="{{ $post }}" class="wq-do">@csrf<input type="hidden" name="do" value="done"><input type="hidden" name="page" value="{{ $p['id'] }}"><input type="hidden" name="change" value="{{ $p['news'][0]['id'] }}"><button class="btn">قرأتُه</button></form>@endif</div></li>@endforeach</ol>
    @else<p class="wq-nil">لا شيء ينتظر من يقرؤه.</p>@endif
</section>

<section class="sl-why" style="overflow-wrap:anywhere" aria-labelledby="wp-all"><header><h3 id="wp-all">الصفحات</h3></header><p class="sub">قُرئ اليوم {{ $used }} من حدِّ {{ $daily }}.</p>
@foreach ($pages as $p)
    <details class="sl-table" id="p-{{ $p['id'] }}" @if (old('page') === $p['id']) open @endif><summary>{{ $p['name'] }} <small class="sub"><bdi>{{ $p['site'] }}</bdi>@if ($p['rival'])، {{ $p['rival'] }}@endif. {{ $p['said'] }}.</small></summary>
        <p class="sub"><a href="{{ $p['url'] }}" rel="noopener noreferrer nofollow" target="_blank">افتح الصفحة</a>. {{ $every[$p['every']] }}{{ $p['words'] ? '، ما فيه: ' . $p['words'] : '، كلُّها' }}. كتبها {{ $p['by'] }}.@if ($p['landed']) حُوِّلنا منها إلى <bdi>{{ \Illuminate\Support\Str::limit($p['landed'], 90) }}</bdi>.@endif</p>
        @isset($finds[$p['id']])@include('market._page_finds', ['f' => $finds[$p['id']]])@endisset
        @if ($p['news'])<ul class="wq-acted">@foreach ($p['news'] as $c)<li><span>{{ $c['said'] }}</span><small><bdi>{{ $c['seen_on'] }}</bdi>{{ $c['done'] ? '، قرأه ' . $c['done'] : '، لم يُقرأ' }}</small></li>@endforeach</ul>@endif
        @if ($mayWrite)@php $was = fn (string $f, $d = null) => old('page') === $p['id'] && old('do') === 'edit' ? old($f) : $d; @endphp
        <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="edit"><input type="hidden" name="page" value="{{ $p['id'] }}">
            @include('market._page_fields', ['was' => $was, 'p' => $p])<button class="btn p">احفظ</button></form>
        <div class="wq-do">
            @if ($p['on'])<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="look"><input type="hidden" name="page" value="{{ $p['id'] }}"><button class="btn">اقرأها الآن</button></form>@endif
            @if ($mayTask && ($p['waiting'] || $p['miss']))<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="task"><input type="hidden" name="page" value="{{ $p['id'] }}"><button class="btn">افتح مهمة</button></form>@endif
            <form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="{{ $p['on'] ? 'off' : 'on' }}"><input type="hidden" name="page" value="{{ $p['id'] }}"><button class="btn ghost">{{ $p['on'] ? 'أوقف المراقبة' : 'أعد المراقبة' }}</button></form></div>@endif
    </details>@endforeach</section>
@elseif (! $mayWrite)
    @include('partials.empty', ['text' => 'لا صفحةَ مراقَبةً لهذه الشركة.'])
@endif

@if ($mayWrite)
<section class="sl-next" id="add"><h3>{{ $pages ? 'صفحةٌ أخرى' : 'ابدأ بصفحةٍ تهمّك' }}</h3><p>صفحةُ أسعار منافس، أو إعلاناتُ جهةٍ حكومية. نحفظ منها ما تغيّر لا الصفحةَ كلَّها، إلا إن طلبت أسعارَها فنحفظ نصَّها. ونحترم الموقعَ إن منع القراءةَ الآلية.</p>
    @php $was = fn (string $f, $d = null) => old('do') === 'add' ? old($f) : ($fill[$f] ?? '' ?: $d); @endphp
    <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="add"><input type="hidden" name="company" value="{{ $company }}">
        <label class="wide">عنوان الصفحة<input class="inp mono" name="url" type="text" inputmode="url" dir="ltr" maxlength="700" required value="{{ $was('url') }}" placeholder="https://example.com/pricing"></label>
        @include('market._page_fields', ['was' => $was, 'p' => null])
        <button class="btn p">راقب الصفحة</button></form>
    @if (! $searches)<p class="wq-nil">لا يبحث Hub في الإنترنت عن صفحات: لم يُختر مزوّد بحث. يقرأ ما تكتب عنوانه وحده.</p>@endif</section>
@endif
@endif
@endsection
