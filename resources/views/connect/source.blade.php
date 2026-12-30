@extends('layouts.app')
@section('title', $p['source']->name.' · الموصلات')
@section('content')
@php
    use App\Support\Connect\Shown\Clock;
    use App\Support\Money\CurrencyCode;
    use App\Support\Platform\Counted;
    $s = $p['source'];
    $door = static fn (string $its): string => route("connect.source.{$its}", $s->id);
    // أوّلُ اختيار: كلُّ ما يقوله دفعةً واحدة، ثمّ كلٌّ وحدَه
    $isFirst = $p['may_manage'] && $p['is_given'] && $p['streams'] && ! array_filter($p['streams'], static fn ($one) => $one['every'] !== null);
@endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">📚</span><div><h2>{{ $s->name }}</h2><p>{{ $p['kind'] }}@if ($p['is_given'])، {{ $p['company'] }}@endif</p></div>
    <span class="bdg {{ $p['is_given'] ? 'ok' : '' }}">{{ $p['state'] }}</span>
    <div class="spacer"></div>
    @if ($p['account'])<a class="btn ghost sm" href="{{ route('connect.account', $p['account']->id) }}">الحساب: {{ $p['account']->name }}</a>@else<a class="btn ghost sm" href="{{ route('connect.index') }}">كل الموصلات</a>@endif
</div>
<div class="wq-case">
@if ($p['held_back'])<p class="wq-say wn">{{ $p['held_back'] }}</p>
@elseif ($p['why_not'])<p class="wq-say wn">{{ $p['why_not'] }}</p>@endif

<section class="tc-form" id="streams" aria-labelledby="h-streams"><h3 id="h-streams">ما يُقرأ منه وإلى أين بلغ @if ($s->zone)<small>الأيام والساعات بتوقيت المصدر: <bdi dir="ltr">{{ $s->zone }}</bdi></small>@endif</h3>
@if ($isFirst)
    <p class="sub">اختر ما يُقرأ ومن أي يوم. كل نوع يُقرأ في موعده المعتاد، ويمكن تغييره بعدها.</p>
    <form method="POST" action="{{ $door('choose') }}">@csrf
        @foreach ($p['streams'] as $one)@if ($one['offers'])<label class="chk"><input type="checkbox" name="datasets[]" value="{{ $one['dataset'] }}" @checked(old('datasets') === null || in_array($one['dataset'], (array) old('datasets'), true))> {{ $one['name'] }}</label>@endif @endforeach
        <label>من يوم <input class="inp" type="date" name="from" value="{{ old('from') }}" max="{{ now()->toDateString() }}"><small>اتركه فارغاً ليُقرأ كل ما يعطيه المزود. وإن كان أقدم مما يعطيه بدأ من أقدم يوم عنده</small></label>
        <button class="btn p">ابدأ بقراءتها</button>
    </form>
@elseif (! $p['streams'])<p class="tc-none">لا يُقرأ من هذا المصدر شيء الآن.</p>
@else
    @foreach ($p['streams'] as $one)@include('connect._stream')@endforeach
@endif
</section>

@if ($p['messages'])@include('connect._messages', ['m' => $p['messages']])@endif

@if ($p['refused'])
<section class="tc-form" id="refused" aria-labelledby="h-refused"><h3 id="h-refused">صفوف لم تُدخل <span class="bdg wn">{{ number_format($p['refused_all']) }}</span> <small>وصلت من المزود ولم تُفهم كاملة، فوُضعت جانباً بسببها</small></h3>
    @if ($p['may_manage'])<form method="POST" action="{{ $door('again') }}" id="aside-form">@csrf</form>@endif
    <ul class="wf-runs">@foreach ($p['refused'] as $one)
        <li><span>@if ($p['may_manage'])<label class="chk"><input type="checkbox" form="aside-form" name="ids[]" value="{{ $one['id'] }}"> {{ $one['dataset'] }}</label>@else{{ $one['dataset'] }}@endif @if ($one['key'])<small><bdi dir="ltr">{{ $one['key'] }}</bdi></small>@endif</span>
            <span>{{ $one['why'] }}@if ($one['field']) ({{ $one['field'] }})@endif<small>آخر مرة {{ Clock::at($one['last_at']) }}@if ($one['times'] > 1)، تكرر {{ Counted::of($one['times'], 'time') }}@endif @unless ($one['may_ask'] || ! $p['may_manage'])، بلا رقم يُسأل عنه @endunless</small></span></li>
    @endforeach</ul>
    @if ($p['refused_all'] > count($p['refused']))<p class="tc-none">يُعرض أحدث {{ count($p['refused']) }}. البقية تظهر بعد أن يُنظر في هذه.</p>@endif
    @if ($p['may_manage'])<div class="wq-invite">
        <button class="btn p sm" form="aside-form">اطلب المختار من جديد</button>
        <label>أو اتركها لأن <input class="inp" form="aside-form" name="why" maxlength="300"></label>
        <button class="btn ghost sm" form="aside-form" formaction="{{ $door('give_up') }}">اترك المختار</button></div>@endif
</section>
@endif

@if ($p['runs'])
<section class="tc-form" id="runs" aria-labelledby="h-runs"><h3 id="h-runs">القراءات الأخيرة</h3>
    <ul class="wf-runs">@foreach ($p['runs'] as $one)
        <li><span>{{ Clock::at($one['at']) }}<small>{{ $one['mode'] }}@if ($one['by'])، طلبها {{ $one['by'] }}@endif</small></span>
            <span><b>{{ $one['dataset'] }}</b> @if ($one['from'])من {{ Clock::day($one['from']) }} إلى {{ Clock::day($one['to']) }} @endif <span class="bdg {{ $one['tone'] }}">{{ $one['state'] }}</span>
                @if ($one['pages'])<small>{{ Counted::of($one['pages'], 'page') }}، جاء فيها {{ Counted::of($one['seen'], 'row') }}@if ($one['fresh'])، جديد {{ number_format($one['fresh']) }}@endif @if ($one['changed'])، تغيّر {{ number_format($one['changed']) }}@endif @if ($one['gone'])، زال {{ number_format($one['gone']) }}@endif @if ($one['refused'])، لم يُدخل {{ number_format($one['refused']) }}@endif</small>@endif
                @if ($one['why'])<small>{{ $one['why'] }}</small>@endif
                @if ($one['due_at'] && $one['due_at']->isFuture())<small>تُستأنف {{ Clock::at($one['due_at']) }}</small>@endif
                @if ($one['unknown'])<small>كلمات لا يعرفها الموصل، فبقي مكانها مجهولاً: <bdi>{{ implode('، ', $one['unknown']) }}</bdi></small>@endif</span>
            @if ($one['may'])<form method="POST" action="{{ route('connect.run', $one['id']) }}">@csrf<button class="btn ghost xs" name="do" value="{{ $one['may'] }}">{{ $one['may'] === 'stop' ? 'أوقفها' : 'أكملها' }}</button></form>@endif</li>
    @endforeach</ul>
</section>
@endif

<section class="sl-src" id="whose" aria-labelledby="h-whose"><h3 id="h-whose">لمن هو</h3><dl>
    <div><dt>الشركة</dt><dd>{{ $p['is_given'] ? $p['company'] : 'لم يُسنَد إلى شركة' }}@if ($p['given_by'])<small> أسنده {{ $p['given_by'] }}، {{ Clock::at($s->given_at) }}</small>@endif</dd></div>
    <div><dt>عملته</dt><dd>{{ $s->currency ? CurrencyCode::label(trim($s->currency)) : 'لم تُذكر' }}</dd></div>
</dl>
@if ($p['may_manage'])
    @if ($p['is_given'])
    <details class="wq-more" @if (old('of')) open @endif><summary>أسنده إلى شركة أخرى</summary>@include('connect._give', ['s' => $s, 'to' => ''])
        <p class="wq-nil">ما قُرئ يبقى للشركة التي كان لها، وما يُقرأ بعدها للجديدة. يلزم أن تدير الشركتين.</p></details>
    <form method="POST" action="{{ $door('back') }}" data-confirm="لا يُقرأ منه جديد لهذه الشركة">@csrf<button class="btn ghost sm danger">استعد المصدر من شركته</button></form>
    @else @include('connect._give', ['s' => $s, 'to' => (string) $s->company_id]) @endif
@endif
</section>
</div>
@endsection
