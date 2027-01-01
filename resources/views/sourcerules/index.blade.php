@extends('layouts.app')
@section('title', 'قواعد المصادر')
@section('content')
@php $when = fn (array $p) => $p['from'] === null && $p['to'] === null ? 'كل الأيام' : trim(($p['from'] === null ? '' : 'من ' . $p['from'] . ' ') . ($p['to'] === null ? 'وما بعده' : 'إلى ' . $p['to'])); @endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">📐</span><div><h2>قواعد المصادر</h2><p>من يُعتمد قوله في كل نوع، وكم تُحفظ الحقائق، ونسيان شخص</p></div>
</div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => 'لم تُفعَّل «المصادر الخارجية» لأي شركة بعد. تُفعَّل لكل شركة من صفحة القدرات.'])
@else
@if (count($companies) > 1)
<form method="GET" action="{{ route('sourcerules.index') }}" class="sl-ask" aria-label="اختيار الشركة">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label><button class="btn">عرض</button>
</form>
@endif
@foreach (['why', 'days', 'value', 'from', 'to', 'seen'] as $k)@error($k)<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror @endforeach
@if (! $isOn)<p class="sl-note">«المصادر الخارجية» مطفأة لهذه الشركة، فلا يُقرأ شيء ولا يُعتمد أحد. ما دخل من قبل ما زال محفوظاً، وتسري عليه المدة والنسيان.</p>@endif

<section class="sl-docs" aria-labelledby="sr-policy"><h3 id="sr-policy" class="rv-h">المرجع لكل نوع</h3>
    <p class="sub">حين يختلف مصدران تُعرض القيمتان، ولا تُكتب واحدة فوق الأخرى.</p>
    <dl class="sl-counts">@foreach ($policy as $p)<div><dt>{{ $p['what'] }}<small>{{ $p['differ'] }}</small></dt><dd><b>{{ $p['from'] }}</b></dd></div>@endforeach</dl>
    @if ($invoiced)<h4>المفوتر من <bdi dir="ltr">{{ $invoiced['from'] }}</bdi> إلى <bdi dir="ltr">{{ $invoiced['to'] }}</bdi>، كما يقوله كل منهما</h4>
    <dl class="sl-counts"><div><dt>أودو، وهو المرجع<small>{{ $invoiced['odoo'] !== null ? 'بعد المرتجعات وقبل الضريبة' : $invoiced['why'] }}@foreach ($invoiced['notes'] as $note). {{ $note }}@endforeach</small></dt><dd>@if ($invoiced['odoo'] !== null)<bdi>{{ $invoiced['odoo'] }}</bdi>@else<span class="nil">غير معروف</span>@endif</dd></div>
        <div><dt>مستندات Hub<small>{{ \App\Support\Platform\Counted::of($invoiced['count'], 'invoice') }}، قبل المرتجعات، وقد يشمل إجماليها الضريبة{{ $invoiced['blank'] ? '. ومنها بلا مبلغ: ' . $invoiced['blank'] : '' }}</small></dt><dd><bdi>{{ $invoiced['hub'] === '' ? 'غير معروف' : $invoiced['hub'] }}</bdi></dd></div></dl>@endif
</section>

@foreach ($facts as $fact => $x)
@php $mine = $draft !== null && $draft['fact'] === $fact ? $draft : null; @endphp
<section class="sl-change" id="{{ $fact }}" aria-labelledby="sr-{{ $fact }}"><h3 id="sr-{{ $fact }}">من يُعتمد قوله: {{ $x['label'] }}</h3>
    <p class="sub">{{ $x['means'] }}</p>
    <ol class="rv-days">@foreach ($x['parts'] as $p)<li class="{{ $p['names'] ? '' : 'none' }}"><b>{{ $p['names'] ? implode('، ثم ', $p['names']) : 'لا متكلم معتمد' }}</b><small>{{ $when($p) }}{{ $p['is_over'] ? '، انتهى إسناد من كان معتمداً' : '' }}@if ($p['is_decided'])، {{ $p['by'] }} في <bdi dir="ltr">{{ $p['at'] }}</bdi>: {{ $p['because'] }}@endif</small></li>@endforeach</ol>
    @if (! $x['telling'])<p class="sl-note">لا مصدر في هذه الشركة يذكر هذا النوع بعد.</p>
    @else
    <form method="GET" action="{{ route('sourcerules.index') }}#{{ $fact }}" class="rv-do" aria-label="معاينة اعتماد {{ $x['label'] }}">
        <input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="fact" value="{{ $fact }}">
        <label>من يوم <input class="inp" type="date" name="from" value="{{ $mine['from'] ?? $x['from'] }}" required></label>
        <label>إلى يوم، أو فارغاً ليبقى <input class="inp" type="date" name="to" value="{{ $mine['to'] ?? '' }}"></label>
        <fieldset><legend>من يُسمع أولاً حين يذكر اثنان الشيء نفسه</legend>
            @foreach ($x['telling'] as $id => $s)<label>{{ $s['name'] }}@if ($s['until'] !== null) (انتهى {{ $s['until'] }})@endif <select class="inp" name="place[{{ $id }}]"><option value="">لا يُعتمد</option>@for ($n = 1; $n <= count($x['telling']); $n++)<option value="{{ $n }}" @selected((string) $n === ($mine['places'][$id] ?? ''))>{{ $n }}</option>@endfor</select></label>@endforeach</fieldset>
        <button class="btn">اعرض أثره أولاً</button>
    </form>
    @endif
    @if ($mine === null && $x['suggested'])<p class="sl-note">المقترح: {{ implode('، ثم ', array_map(fn ($id) => $x['telling'][$id]['name'], array_keys($x['suggested']))) }}. من وقع عنده الأمر قبل من نقل عنه. <a href="{{ route('sourcerules.index', ['company' => $company, 'fact' => $fact, 'from' => $x['from'], 'place' => $x['suggested']]) }}#{{ $fact }}">اعرض أثر المقترح</a></p>@endif
    @if ($mine !== null && $mine['refused'] !== null)<p class="sl-note bad" role="alert">{{ $mine['refused'] }}</p>
    @elseif ($mine !== null)
    <div class="rv-draft" role="region" aria-label="أثر هذا الاعتماد">
        <h4>{{ $mine['names'] ? 'لو اعتُمد ' . implode('، ثم ', $mine['names']) : 'لو لم يتكلم أحد' }}</h4>
        @if ($mine['days'] !== null)<p class="sub">«المطلوب في المتاجر» من <bdi dir="ltr">{{ $mine['days']['from'] }}</bdi> إلى <bdi dir="ltr">{{ $mine['days']['to'] }}</bdi></p>
        <dl class="sl-counts">@foreach (['before' => 'الآن', 'after' => 'بعد الاعتماد'] as $k => $n)<div><dt>{{ $n }}@if ($mine[$k]['why'] === null)<small>{{ \App\Support\Platform\Counted::of($mine[$k]['orders'], 'order') }}</small>@endif</dt>
            <dd>@if ($mine[$k]['why'] !== null)<span class="nil">لا يُجمع شيء</span>@else @forelse ($mine[$k]['amounts'] as $a)<div><bdi>{{ $a['text'] }}</bdi></div>@empty<span class="nil">لا طلبات</span>@endforelse @endif</dd></div>@endforeach</dl>
        @elseif ($fact === 'order_amount')<p class="sub">أيام لم تأتِ بعد، فلا رقم يُقارن.</p>
        @else<p class="sub">يغيّر من يُسمع عند مقارنة الطلب بما دُفع عنه في المطابقة التالية. لا رقم يُجمع منه.</p>@endif
        <form method="POST" action="{{ route('sourcerules.speak') }}" class="rv-do">@csrf
            <input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="fact" value="{{ $fact }}"><input type="hidden" name="from" value="{{ $mine['from'] }}"><input type="hidden" name="to" value="{{ $mine['to'] }}"><input type="hidden" name="seen" value="{{ $mine['seen'] }}">
            @foreach ($mine['sources'] as $id)<input type="hidden" name="sources[]" value="{{ $id }}">@endforeach
            <label>السبب، ويبقى مع القرار <input class="inp" name="why" maxlength="500" value="{{ old('why') }}" required></label><button class="btn p">{{ $mine['names'] ? 'اعتمد هذا الترتيب' : 'لا تعتمد أحداً في هذه الأيام' }}</button>
        </form>
    </div>
    @endif
</section>
@endforeach

<section class="sl-docs" aria-labelledby="sr-keep"><h3 id="sr-keep" class="rv-h">كم تُحفظ الحقائق</h3>
    <p class="sub">بلا مدة تبقى كلها. ومع المدة يُحذف كل ليلة ما مضى أجله بكل حالاته، ولا يدخل ثانية. الأرقام القديمة تنقص حينها.</p>
    <form method="POST" action="{{ route('sourcerules.keep') }}" class="rv-do">@csrf<input type="hidden" name="company" value="{{ $company }}">
        <label>النوع <select class="inp" name="dataset">@foreach ($limits as $l)<option value="{{ $l->dataset }}" @selected($l->dataset === old('dataset'))>{{ \App\Support\Fabric\Datasets\Words::dataset($l->dataset) }}</option>@endforeach</select></label>
        <label>المدة بالأيام، أو فارغة لتبقى <input class="inp" type="number" name="days" min="{{ $least }}" max="36500" inputmode="numeric" value="{{ old('days') }}"></label>
        <label>السبب <input class="inp" name="why" maxlength="300" required></label>
        <button class="btn" data-confirm="ما مضى أجله يُحذف الليلة ولا يعود. أتحفظ هذه المدة؟">احفظ المدة</button></form>
    @php $chosen = array_values(array_filter($limits, fn ($l) => $l->version !== null)); @endphp
    @if (! $chosen)<p class="sub">لم تُختر مدة لنوع بعد: كل ما دخل محفوظ.</p>
    @else<div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">النوع</th><th scope="col">يبقى</th><th scope="col">من اختار</th></tr></thead>
        <tbody>@foreach ($chosen as $l)<tr><th scope="row">{{ \App\Support\Fabric\Datasets\Words::dataset($l->dataset) }}</th><td>{{ $l->days === null ? 'بلا نهاية' : \App\Support\Platform\Counted::of($l->days, 'day') }}@if ($l->own !== null && $l->days !== $l->own)<small class="sub">اخترت {{ \App\Support\Platform\Counted::of($l->own, 'day') }}، وقاعدة أخرى تلزم بأطول منها</small>@endif</td><td>{{ $l->setBy ?? 'حساب محذوف' }}، <bdi dir="ltr">{{ $l->setAt?->format('Y-m-d') }}</bdi></td></tr>@endforeach</tbody></table></div>@endif
</section>

<section class="sl-docs" aria-labelledby="sr-forget"><h3 id="sr-forget" class="rv-h">نسيان شخص</h3>
    <p class="sub">يُزال ما يربط طلباته ودفعاته به في هذه الشركة، وتبقى المبالغ والأيام. لا رجعة فيه. وما كتبه أودو أو Hub عنه يُزال في مكانه هناك.</p>
    <form method="POST" action="{{ route('sourcerules.forget') }}" class="rv-do" autocomplete="off">@csrf<input type="hidden" name="company" value="{{ $company }}">
        <label>يُعرف بـ <select class="inp" name="kind">@foreach ($people as $k => $n)<option value="{{ $k }}" @selected($k === old('kind'))>{{ $n }}</option>@endforeach</select></label>
        <label>ما هو <input class="inp" name="value" maxlength="200" dir="ltr" autocomplete="off" required></label>
        <button class="btn" data-confirm="يُزال ما يربط هذا الشخص بطلباته ودفعاته، ولا يمكن إرجاعه. أتنساه؟">انسَ هذا الشخص</button></form>
</section>
@endif
@endsection
