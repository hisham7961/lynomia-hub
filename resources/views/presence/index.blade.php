@extends('layouts.app')
@section('title', 'الحضور الرقمي')
@section('content')
@php
    use App\Support\Insights\Strategy\Presence\PresenceWatch;
    use App\Support\Platform\Counted;
    $post = route('presence.act');
    $jump = fn (array $n) => match ($n['kind']) { 'twice' => '#twice', 'quiet' => '#a-' . $n['id'], 'tm', 'brand_site' => '#b-' . $n['id'], default => '#s-' . $n['id'] };
@endphp
<div class="lx-head" style="--mh:var(--azure)"><span class="lx-ico" aria-hidden="true">🌐</span><div><h2>الحضور الرقمي</h2><p>مواقعُنا وحساباتُنا وعلاماتُنا: ما يعمل منها الآن، وما يحتاج نظراً</p></div></div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ لها «الحضور الرقمي» بعد. يُفعَّل لكلِّ شركةٍ من مركز القدرات.' : 'لم يُفعَّل الحضورُ الرقمي لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@include('strategy._company', ['to' => 'presence.index'])
@if (! $all['sites'] && ! $all['accounts'] && ! $all['brands'])
    @include('partials.empty', ['text' => 'لا موقعَ مسجلاً لهذه الشركة ولا حساب.'] + ($maySite ? ['cta' => route('m.create', 'websites'), 'ctaLabel' => 'أضف موقعاً'] : []))
@else
<section class="sl-change" aria-labelledby="pr-now"><h3 id="pr-now">مواقعُنا الآن</h3>
    @if ($stand['of'])<p class="sl-fig">{{ $stand['up'] }} من {{ $stand['of'] }} <small>{{ $stand['up'] === $stand['of'] ? 'تُجيب كلُّها' : 'تُجيب' }}</small></p><p class="sub">آخرُ فحصٍ {{ PresenceWatch::when($stand['last']) }}.@if ($stand['unknown']) ولا نعرف حالَ {{ Counted::of($stand['unknown'], 'site') }}.@endif</p>
    @elseif ($all['sites'])<p class="sl-fig">لا نعرف</p><p class="sub">لا يُفحص موقعٌ من مواقع الشركة الآن. فعّل مراقبتَه من سطره أدناه.</p>@endif
    @if ($needs)<ul class="wq-acted">@foreach ($needs as $n)<li><span><a href="{{ $jump($n) }}">{{ $n['said'] }}</a></span><small>{{ $n['why'] }}</small></li>@endforeach</ul>
    @else<p class="wq-nil">لا شيء مما نقيسه يحتاج نظراً الآن.</p>@endif
</section>

@if ($all['sites'])<section class="sl-src" aria-labelledby="pr-sites"><h3 id="pr-sites">المواقع</h3>
    @error('site')<p class="wq-say bad">{{ $message }}</p>@enderror
    @foreach ($all['sites'] as $s)@include('presence._site', ['s' => $s])@endforeach</section>@endif

@if ($all['accounts'])<section class="sl-src" aria-labelledby="pr-acc"><h3 id="pr-acc">الحسابات</h3><ul class="wq-acted">@foreach ($all['accounts'] as $a)
    <li id="a-{{ $a['id'] }}"><span><a href="{{ route('m.show', ['social', $a['id']]) }}">{{ $a['name'] }}</a>@if ($a['status'] && ! $a['active'])، {{ $a['status'] }}@endif</span><small>{{ $a['said'] }} {{ $a['post_said'] }}</small></li>@endforeach</ul></section>@endif

@if ($all['brands'])<section class="sl-src" aria-labelledby="pr-br"><h3 id="pr-br">العلامات</h3><ul class="wq-acted">@foreach ($all['brands'] as $b)
    <li id="b-{{ $b['id'] }}"><span><a href="{{ route('m.show', ['brands', $b['id']]) }}">{{ $b['name'] }}</a>@if ($b['status'] && $b['status'] !== 'نشطة')، {{ $b['status'] }}@endif</span>
        <small>{{ $b['tm'] }}
            @if ($b['loose'])<bdi>{{ $b['host'] }}</bdi> بلا سجلّ.@if ($maySite) <a href="{{ route('m.create', ['websites', 'name' => $b['name'], 'url' => 'https://' . $b['host']]) }}">أضف سجلَّه</a>@endif
            @elseif ($b['site_id'])<a href="#s-{{ $b['site_id'] }}"><bdi>{{ $b['host'] }}</bdi></a>@elseif ($b['host'])<bdi>{{ $b['host'] }}</bdi>@endif</small></li>@endforeach</ul></section>@endif

@if ($all['twice'])<section class="sl-src" id="twice"><h3>نطاقٌ له أكثرُ من سجلّ</h3><p class="sub">اختر السجلَّ الذي يبقى وانقل إليه ما ينقصه، ثم احذف الآخرَ من صفحته. ولا يُضاف سجلٌّ جديدٌ لنطاقٍ مسجَّل.</p>
    @foreach ($all['twice'] as $t)<ul class="wq-acted" aria-label="{{ $t['host'] }}">@foreach ($t['rows'] as $w)
        <li><span><a href="{{ route('m.show', ['websites', $w['id']]) }}">{{ $w['name'] }}</a> <bdi class="mono">{{ \Illuminate\Support\Str::limit(preg_replace('#^https?://#', '', $w['url']), 60) }}</bdi></span>
            <small>{{ $w['said'] }}</small></li>@endforeach</ul>@endforeach</section>@endif
@endif

@if ($ownerless['rows'])<section class="sl-src"><h3>مواقعُ بلا شركة</h3><p class="sub">سُجّلت قبل أن تُنسب إلى شركة، فلا تظهر في صفحة أيِّ شركة.</p><ul class="wq-acted">@foreach ($ownerless['rows'] as $w)
    <li><span><a href="{{ route('m.show', ['websites', $w['id']]) }}">{{ $w['name'] }}</a> <bdi class="mono">{{ $w['host'] }}</bdi></span>
        @if ($mayWrite)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="own"><input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="site" value="{{ $w['id'] }}"><button class="btn">انسبه إلى {{ $companies[$company] }}</button></form>@endif</li>@endforeach</ul>
    @if ($ownerless['more'])<p class="wq-nil">وبقي {{ Counted::of($ownerless['more'], 'site') }} غير معروض. انسب ما ظهر ليظهر ما بعده.</p>@endif</section>@endif
@endif
@endsection
