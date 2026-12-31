@extends('layouts.app')
@section('title', 'المطلوب في المتاجر')
@section('content')
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🛒</span><div><h2>المطلوب في المتاجر</h2><p>ما طلبه العملاء في المتاجر المتصلة، بيوم الطلب. ليس مفوتراً ولا مدفوعاً</p></div>
</div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركة فُعّلت لها «المصادر الخارجية» وفيها متجر متصل بعد.' : 'لا شركة من شركاتك فيها متجر متصل بعد.'])
@else
@php $names = array_column($t['voices'], 'name', 'id'); @endphp
<form method="GET" action="{{ route('storesales.index') }}" class="sl-ask" aria-label="اختيار الشركة والفترة">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $f['company'])>{{ $n }}</option>@endforeach</select></label>
    <label>الفترة <select class="inp" name="period" data-submit-on-change>@foreach (\App\Support\Insights\Sales\SalesScreen::PERIODS as $k => $n)<option value="{{ $k }}" @selected($k === $f['period'])>{{ $n }}</option>@endforeach</select></label>
    @if ($f['period'] === 'custom')
        <label>من <input class="inp" type="date" name="from" value="{{ $f['from'] }}" required></label>
        <label>إلى <input class="inp" type="date" name="to" value="{{ $f['to'] }}" required></label>
    @endif
    <button class="btn">عرض الأرقام</button>
</form>
@if ($bad)<p class="sl-note bad" role="alert">تعذّرت قراءةُ الفترة: {{ $bad }}. المعروضُ الشهرُ حتى أمس؛ صحّح التاريخين وأعِد العرض.</p>@endif

@if ($t['total'] !== null)
<section class="sl-change" aria-labelledby="st-h1">
    <h3 id="st-h1">المطلوب <small class="sub"><bdi dir="ltr">{{ $f['from'] }}</bdi>@if ($f['from'] !== $f['to']) إلى <bdi dir="ltr">{{ $f['to'] }}</bdi>@endif</small></h3>
    @if ($t['total']['state'] === 'told')
        @forelse ($t['total']['amounts'] as $a)<p class="sl-fig"><bdi dir="ltr">{{ $money($a['amount']) }}</bdi> <small>{{ $a['label'] }}</small></p>@empty<p class="sl-fig"><span class="nil">@if ($t['missing'] || $t['unsure'])غير معلوم. لا طلب فيما قُرئ من هذه الأيام، ولا يعني ذلك أنه لم يُطلب شيء.@else لا طلبات في هذه الأيام. هذا ما قالته المتاجر، لا بيانات ناقصة.@endif</span></p>@endforelse
        @if ($t['missing'])<p class="sl-note bad">@if ($t['total']['amounts'])الرقم أقل مما طُلب: @endif{{ $t['lacks'] }}.</p>@endif
        @if ($t['unsure'])<p class="sl-note">لا يُعرف إلى أين قُرئ {{ implode('، و', $t['unsure']) }}، فقد يكون طُلب أكثر من هذا.</p>@endif
        <ul class="sl-notes">@if ($t['total']['orders'] > 0)<li>{{ \App\Support\Platform\Counted::of($t['total']['orders'], 'order') }}@if ($t['total']['asked'] > 0). وينتظر {{ \App\Support\Platform\Counted::of($t['total']['asked'], 'order') }} منها جواباً عن ربطه بآخر، فقد يكون بيع معدوداً مرتين حتى يُجاب: <a href="{{ route('sourcereview.index', ['company' => $f['company'], 'tab' => 'questions', 'kind' => 'order']) }}">أسئلة الربط</a>@else، كلٌّ منها مرة واحدة@endif{{ $t['total']['again'] > 0 ? '، وذُكر ' . \App\Support\Platform\Counted::of($t['total']['again'], 'order') . ' في متجر آخر فلم يُعدّ ثانية' : '' }}.</li>@endif
            @foreach ($t['total']['speaks'] as $s)<li>المعتمد @if ($s['from'] !== null)<bdi dir="ltr">{{ $s['from'] }}</bdi>@if ($s['to'] !== $s['from']) إلى <bdi dir="ltr">{{ $s['to'] }}</bdi>@endif: @endif{{ implode('، و', $s['sources']) }}. {{ $s['because'] }}</li>@endforeach</ul>
    @else
        <p class="sl-note">{{ $t['total']['why'] }}.@if ($isOwner) <a href="{{ route('sourcerules.index', ['company' => $f['company']]) }}">اعتمد من يتكلم عن المطلوب</a>@else الاعتماد للمالك.@endif</p>
    @endif
</section>
@endif

<section class="sl-docs" aria-labelledby="st-h2"><h3 id="st-h2" class="rv-h">{{ $f['source'] === '' ? 'ما قاله كل متجر' : ($names[$f['source']] ?? 'متجر واحد') . ' وحده' }}</h3>
    @if ($f['source'] !== '')<p class="sub"><a href="{{ route('storesales.index', array_diff_key($keep, ['source' => 1])) }}">كل المتاجر</a></p>@endif
    <div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">المتجر</th><th scope="col">المطلوب</th><th scope="col">الطلبات</th><th scope="col">إلى أين قُرئ</th><th scope="col">مكانه من المجموع</th></tr></thead>
        <tbody>@foreach ($t['voices'] as $v)<tr>
            <th scope="row">@if ($f['source'] === '')<a href="{{ route('storesales.index', ['source' => $v['id']] + $keep) }}">{{ $v['name'] }}</a>@else{{ $v['name'] }}@endif @if ($v['until'] !== null)<small class="sub">انتهى إسناده <bdi dir="ltr">{{ $v['until'] }}</bdi></small>@endif</th>
            <td class="mono">@forelse ($v['amounts'] as $a)<div><bdi dir="ltr">{{ $money($a['amount']) }}</bdi> {{ $a['label'] }}</div>@empty<span class="nil">{{ $v['is_unknown'] ? 'غير معلوم' : 'لا طلبات' }}</span>@endforelse</td>
            <td>@if ($v['is_unknown'])<span class="nil">غير معلوم</span>@else{{ number_format($v['orders']) }}@endif @if ($v['booked'] !== null && $v['orders'] > 0)<small class="sub">{{ $v['booked'] === 0 ? 'لا أمر لها في أودو' : 'لـ' . number_format($v['booked']) . ' منها أمر في أودو' }}</small>@endif</td>
            <td>{{ $v['reach']['text'] }}@if ($v['reach']['aside'] > 0)<small class="sub">ورُدّ مما قاله {{ \App\Support\Platform\Counted::of($v['reach']['aside'], 'row') }} لا تُقرأ</small>@endif</td>
            <td><span class="bdg {{ ['speaks' => 'ok', 'partly' => 'wn'][$v['standing']] ?? '' }}">{{ $v['standing_label'] }}</span>@if ($v['is_later'])<small class="sub">أُسند بعد آخر قرار، فلم يُسأل عنه</small>@endif</td></tr>@endforeach</tbody></table></div>
</section>

<section class="sl-docs" aria-labelledby="st-h3"><h3 id="st-h3" class="rv-h">{{ $t['total'] !== null && $t['total']['state'] === 'told' ? 'الطلبات التي جُمعت' : 'الطلبات خلف هذه الأرقام' }}</h3>
    @if ($records->isEmpty())<p class="sub">{{ $t['missing'] || $t['unsure'] || array_filter(array_column($t['voices'], 'is_unknown')) ? 'لا طلب فيما قُرئ من هذه الأيام.' : 'لا طلب في هذه الأيام.' }}</p>
    @else<div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">الطلب</th><th scope="col">المتجر</th><th scope="col">اليوم</th><th scope="col">الحالة</th><th scope="col">القيمة</th><th scope="col">متى عرفناه</th></tr></thead>
        <tbody>@foreach ($records as $x)<tr><th scope="row"><a href="{{ route('sourcereview.record', ['dataset' => $x['dataset'], 'source' => $x['source'], 'key' => $x['key']]) }}"><bdi>{{ $x['number'] }}</bdi></a></th><td>{{ $x['source_name'] }}</td><td><bdi dir="ltr">{{ $x['day'] }}</bdi></td><td>{{ $x['state_label'] }}</td>
            <td class="mono"><span><bdi dir="ltr">{{ $money($x['amount']) }}</bdi> {{ $x['label'] }}</span></td><td>@if ($x['taken_at'] !== null)<bdi dir="ltr">{{ $x['taken_at']->setTimezone(config('app.timezone'))->format('Y-m-d H:i') }}</bdi>@endif @if ($x['states'] > 1)<small class="sub">{{ \App\Support\Platform\Counted::of($x['states'], 'case') }}</small>@endif</td></tr>@endforeach</tbody></table></div>
        @include('partials.pagination', ['paginator' => $records])@endif</section>

<section class="sl-src" aria-labelledby="st-h4"><h3 id="st-h4">من أين هذا الرقم</h3>
    <dl><div><dt>التعريف</dt><dd>{{ $t['definition'] }}</dd></div>
        @if ($hasBooks)<div><dt>المفوتر والمؤكد</dt><dd>في <a href="{{ route('companysales.index', ['company' => $f['company'], 'period' => $f['period']] + ($f['period'] === 'custom' ? ['from' => $f['from'], 'to' => $f['to']] : [])) }}">مبيعات الشركة</a> من أودو. طلب المتجر وأمره في أودو بيع واحد، فلا يُجمع الرقمان.</dd></div>@endif
        <div><dt>ما لا يتفق</dt><dd><a href="{{ route('sourcereview.index', ['company' => $f['company']]) }}">مراجعة المصادر</a>: ما ينتظر ربطاً، وما يختلف فيه المتجر وأودو والدفع.</dd></div></dl></section>
@endif
@endsection
