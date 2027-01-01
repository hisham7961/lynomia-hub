@extends('layouts.app')
@section('title', 'تدقيق الدفاتر')
@section('content')
@include('companybooks._head', ['title' => 'تدقيق الدفاتر', 'sub' => 'أرقامٌ في الدفتر لا يوافق بعضُها بعضاً. كلُّ ملاحظةٍ بمستندها، والتصحيحُ في أودو', 'ask' => false, 'f' => ['period' => ''], 'back' => route('companybooks.index', array_filter(['company' => $pick]))])
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلٌ تدقيقُ دفاترها بعد. فعّل «تدقيق الدفاتر» لها، ويلزمه «دفاتر أودو المستوردة».' : 'لم يُفعَّل تدقيقُ دفاتر أيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@php
    $q = fn (array $x = []) => route('companybooks.audit', array_filter($x + ['company' => $pick, 'state' => $state === 'waiting' ? null : $state, 'check' => $check]));
    $tone = ['high' => 'bad', 'medium' => 'wn', 'low' => ''];
    $asked = collect($checks)->filter(fn ($c) => $c['years'] !== []);
@endphp
<form method="GET" action="{{ route('companybooks.audit') }}" class="sl-ask" aria-label="اختيار الشركة والفحص">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $pick)>{{ $n }}</option>@endforeach</select></label>
    <label>الفحص <select class="inp" name="check" data-submit-on-change><option value="">كلُّ الفحوص</option>@foreach ($checks as $c)<option value="{{ $c['key'] }}" @selected($c['key'] === $check)>{{ $c['title'] }}@if ($c['waiting']) ({{ $c['waiting'] }})@endif</option>@endforeach</select></label>
    <input type="hidden" name="state" value="{{ $state }}"><button class="btn">عرض</button>
</form>
@if ($asked->isEmpty())
    @include('partials.empty', ['text' => 'لم تُفحص دفاترُ هذه الشركة بعد. الفحصُ كلَّ صباح، بعد أن يكتمل استيرادُ أمس.'])
@else
<nav class="tabs" aria-label="حالُ الملاحظة">@foreach (\App\Support\Insights\Books\Audit\BooksFindings::STATES as $k => $n)<a class="tab {{ $k === $state ? 'on' : '' }}" @if ($k === $state) aria-current="page" @endif href="{{ $q(['state' => $k === 'waiting' ? null : $k]) }}">{{ $n }} <b>{{ $counts[$k] }}</b></a>@endforeach</nav>
@if ($rows->isEmpty())
    @include('partials.empty', ['text' => $check ? 'لا ملاحظةَ من هذا الفحص بهذه الحال.' : ['waiting' => 'لا ملاحظةَ تنتظر قراراً. ما لم يُفحص مذكورٌ أدناه بسببه.', 'said' => 'لم يُقل في ملاحظةٍ شيءٌ بعد.', 'gone' => 'لم تزُل ملاحظةٌ بعد.'][$state]])
@else
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">الملاحظات، الأشدُّ أوّلاً</caption>
    <thead><tr><th scope="col">السجلّ</th><th scope="col">ما لوحظ</th><th scope="col">اليوم</th><th scope="col">المبلغ</th><th scope="col">{{ $state === 'said' ? 'القرار' : 'الأهمّيّة' }}</th></tr></thead>
    <tbody>@foreach ($rows as $x)<tr>
        <th scope="row"><a href="{{ route('companybooks.finding', $x['id']) }}"><bdi>{{ $x['reference'] }}</bdi></a>@if ($x['party'])<br><small>{{ $x['party'] }}</small>@endif</th>
        <td><span>{{ $x['condition'] }}<br><small>{{ $x['title'] }}</small></span></td><td>{{ $x['day'] ?? '—' }}</td><td class="mono">{{ $fig($x['amount'], $x['currency']) }}</td>
        <td><span>@if ($state === 'said'){{ $x['decision']['label'] }}@if ($x['decision']['by'])<br><small>{{ $x['decision']['by'] }}</small>@endif
            @else<span class="bdg {{ $tone[$x['severity']] }}">{{ $x['severity_label'] }}</span>@if ($x['decision'] && ! $x['decision']['holds'] && $state === 'waiting')<br><small>تبدّل السجلُّ بعد قرارٍ سابق</small>@elseif ($x['back_at'] && $state === 'waiting')<br><small>زالت ثم عادت</small>@endif @endif</span></td></tr>@endforeach</tbody></table></div>
@include('partials.pagination', ['paginator' => $rows])
@unless ($names)<p class="sub">أسماءُ الأطراف لا تظهر لحسابك.</p>@endunless
@endif

<section class="sl-src" aria-labelledby="au-h2"><h3 id="au-h2">ما فُحص وما لم يُفحص</h3>
    <dl>@foreach ($checks as $c)@continue($check && $c['key'] !== $check)
        @php $none = fn ($y) => in_array($y['code'], ['before', \App\Support\Insights\Books\Audit\AuditAnswer::NOTHING], true); $by = collect($c['years'])->groupBy(fn ($y) => $none($y) ? 'none' : $y['status']);
            $on = fn ($s) => ($by[$s] ?? collect())->pluck('year')->implode('، '); $first = $c['years'][0] ?? null; @endphp
        <div><dt>{{ $c['title'] }}</dt><dd>
            @if ($c['waiting'])<a href="{{ $q(['check' => $c['key'], 'state' => null]) }}">{{ $c['waiting'] }} تنتظر قراراً</a>.@endif
            @if ($first === null)لم يُسأل بعد.
            @elseif ($c['now']){{ ['clean' => 'لا شيءَ يُلاحظ الآن.', 'found' => $c['waiting'] ? '' : 'كلُّ ما لوحظ قيل فيه.', 'not_checked' => $none($first) ? 'لا سجلَّ من هذا الصنف.' : 'لم يُفحص: ' . $first['said'] . '.'][$first['status']] }}
            @else @if ($on('found') && ! $c['waiting'])كلُّ ما لوحظ قيل فيه.@endif @if ($on('clean'))لا شيءَ يُلاحظ في {{ $on('clean') }}.@endif
                @foreach (($by['not_checked'] ?? collect())->groupBy('said') as $why => $ys)<span>لم يُفحص في {{ $ys->pluck('year')->implode('، ') }}: {{ $why }}.</span> @endforeach
                @if ($on('none'))<span class="sub">لا سجلَّ من هذا الصنف في {{ $on('none') }}.</span>@endif @endif
            @foreach ($first['notes'] ?? [] as $n)<br><small>{{ $n }}</small>@endforeach
            @if ($check)<br><small>القاعدة: {{ $c['rule'] }}</small>@endif</dd></div>@endforeach
        @if ($hidden && ! $check)<div><dt>{{ implode('، ', $hidden) }}</dt><dd>محجوبٌ عن حسابك مع رصيد البنوك أو التكلفة.</dd></div>@endif</dl>
    <p class="tc-none">السنةُ الجارية والتي قبلها تُفحص كلَّ صباح، وما قبلهما كلَّ أسبوع. ولا يُفحص هنا ما ليس في المستورد: كشفُ البنك، والأصولُ الثابتة، وفواتيرُ المورّدين مستنداتٍ.</p>
</section>
@endif
@endif
@endsection
