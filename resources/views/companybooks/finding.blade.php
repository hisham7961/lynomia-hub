@extends('layouts.app')
@section('title', $f['title'])
@section('content')
@include('companybooks._head', ['title' => $f['reference'], 'sub' => $f['condition'], 'ask' => false, 'companies' => [], 'f' => ['period' => ''], 'back' => route('companybooks.audit', ['company' => $company]), 'backLabel' => 'تدقيق الدفاتر'])
@php
    $say = fn (array $x) => match ($x['type']) { 'money' => $fig($x['value'], $x['currency']), 'day' => new \Illuminate\Support\HtmlString('<bdi dir="ltr">' . e($x['value']) . '</bdi>'), default => $x['value'] };
    $on = fn (?string $d) => $d === null ? '' : substr($d, 0, 10);
@endphp
<section class="sl-change" aria-labelledby="fd-h1">
    <h3 id="fd-h1">{{ $f['title'] }} <span class="bdg {{ ['high' => 'bad', 'medium' => 'wn', 'low' => ''][$f['severity']] }}">{{ $f['severity_label'] }}</span></h3>
    <dl class="tc-spec">@if ($f['amount'] !== null)<div><dt>{{ $f['amount_label'] }}</dt><dd><b>{{ $fig($f['amount'], $f['currency']) }}</b></dd></div>@endif @foreach ($f['facts'] as $x)<div><dt>{{ $x['label'] }}</dt><dd>{{ $say($x) }}</dd></div>@endforeach
        @if ($f['party'])<div><dt>الطرف</dt><dd>{{ $f['party'] }}</dd></div>@elseif ($f['party_hidden'])<div><dt>الطرف</dt><dd>محجوبٌ عن حسابك</dd></div>@endif
        <div><dt>لوحظ أوّلَ مرّة</dt><dd><bdi dir="ltr">{{ $on($f['first_seen']) }}</bdi></dd></div></dl>
    <p class="sl-note">{{ $f['rule'] }}@unless ($f['sure']) قد يكون السجلُّ صحيحاً: هذه ممّا يستحقّ نظرة.@endunless</p>
    @if ($f['state'] === 'gone')<p class="sl-note">زالت هذه الملاحظةُ في <bdi dir="ltr">{{ $on($f['gone_at']) }}</bdi>: لم يعد الفحصُ يجدها.</p>@endif
</section>

@if ($f['state'] !== 'gone' || $f['decision'])
<section class="sl-next" aria-labelledby="fd-h2">
    <h3 id="fd-h2">{{ $f['state'] === 'said' ? 'القرار: ' . $f['decision']['label'] : 'ما القرار؟' }}</h3>
    @if ($d = $f['decision'])
    <p>@if (! $d['holds'])قرارٌ سابقٌ على السجلِّ قبل أن يتبدّل: {{ $d['label'] }}. @endif @if ($d['reason'])«{{ $d['reason'] }}» @endif <span class="sub">{{ $d['by'] ?? 'حسابٌ حُذف' }}، <bdi dir="ltr">{{ $on($d['at']) }}</bdi></span></p>@endif
    @if ($f['task'])<p>المهمّة: <a href="{{ route('m.show', ['tasks', $f['task']['id']]) }}">{{ $f['task']['title'] }}</a> <span class="bdg {{ hub_tone($f['task']['status']) }}">{{ $f['task']['status'] }}</span>@if (! $f['task']['open'] && $f['state'] === 'waiting') وقد أُغلقت والملاحظةُ قائمة.@endif</p>
    @elseif ($f['has_task'])<p class="sub">لهذه الملاحظة مهمّةٌ خارج ما يظهر لحسابك من المهام.</p>@endif
    @if ($f['state'] === 'waiting')
    <p class="sub">{{ $f['do'] }}</p>
    @if ($why)<p class="sl-note">{{ $why }}</p>
    @else
    <form method="POST" action="{{ route('companybooks.decide', $f['id']) }}" class="sl-task">@csrf<input type="hidden" name="seen" value="{{ $f['seen'] }}">
        <label class="wide">السبب، وهو لازمٌ لقبوله كما هو <textarea class="inp" name="reason" rows="2" maxlength="{{ \App\Support\Insights\Books\Audit\FindingDecision::REASON_MAX }}">{{ old('reason') }}</textarea></label>
        @error('reason')<p class="sl-note bad wide" role="alert">{{ $message }}</p>@enderror
        <button class="btn" name="decision" value="fine">السجلُّ صحيح</button><button class="btn" name="decision" value="accepted">اقبله كما هو</button></form>
    @if ($opens)
    <details class="sl-no"><summary class="btn ghost">يحتاج عملاً: افتح مهمّة</summary>
        <form method="POST" action="{{ route('companybooks.decide', $f['id']) }}" class="sl-task">@csrf<input type="hidden" name="seen" value="{{ $f['seen'] }}">
            <label class="wide">عنوان المهمّة <input class="inp" name="title" maxlength="200" required value="{{ old('title', $draft) }}"></label>
            <label>المسؤول <select class="inp" name="assignee_id"><option value="">بلا مسؤولٍ بعد</option>@foreach ($people as $id => $n)<option value="{{ $id }}" @selected(old('assignee_id') === $id)>{{ $n }}</option>@endforeach</select></label>
            <label>الموعد <input class="inp" type="date" name="due" min="{{ now()->toDateString() }}" value="{{ old('due', now()->addDays(7)->toDateString()) }}"></label>
            @foreach (['title', 'assignee_id', 'due'] as $k)@error($k)<p class="sl-note bad" role="alert">{{ $message }}</p>@enderror @endforeach
            <button class="btn p" name="decision" value="task">أنشئ المهمّة</button></form>
        <p class="sub">تحمل المهمّةُ رقمَ المستند ورابطَه، بلا مبلغٍ ولا اسم.</p></details>@endif
    @endif
    @elseif ($f['state'] === 'said' && $why === null)
    <form method="POST" action="{{ route('companybooks.decide', $f['id']) }}" class="sl-no">@csrf<input type="hidden" name="seen" value="{{ $f['seen'] }}"><button class="btn ghost" name="decision" value="{{ \App\Support\Insights\Books\Audit\FindingDecision::AGAIN }}">أعِدها إلى الانتظار</button></form>
    @endif
</section>
@endif

@php $doc = $document; @endphp
<section class="sl-src" aria-labelledby="fd-h3"><h3 id="fd-h3">{{ $doc['name'] ? 'المستندُ كما هو في المستورد' : 'أين تقرؤه' }}</h3>
    @if ($doc['url'])<p><a class="btn ghost sm" href="{{ $doc['url'] }}">{{ $doc['link'] }}</a></p>@endif
    @if ($doc['head'])<dl>@foreach ($doc['head'] as $x)<div><dt>{{ $x['label'] }}</dt><dd>{{ $say($x) }}</dd></div>@endforeach</dl>@endif
    @foreach ($doc['notes'] as $n)<p class="sl-note">{{ $n }}</p>@endforeach
    @if (! $doc['name'] && ! $doc['url'] && ! $doc['notes'])<p class="sub">لا مستندَ واحداً خلف هذه الملاحظة: هي عن تسلسلٍ كامل، وأرقامُه أعلاه.</p>@endif
    <p class="tc-none">مستوردٌ من أودو للقراءة. ابحث عن «{{ $f['reference'] }}» هناك لتصحيحه.</p>
</section>
@if ($doc['items'])
<section class="sl-src" aria-labelledby="fd-h4">@php $costed = $f['kind'] === 'order'; @endphp<h3 id="fd-h4">{{ $costed ? 'بنودُ الأمر' : 'بنودُ الفاتورة' }}</h3><div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">البند</th><th scope="col">الكميّة</th><th scope="col">المبلغ</th>@if ($costed)<th scope="col">تكلفةُ الوحدة</th>@endif</tr></thead>
        <tbody>@foreach ($doc['items'] as $l)<tr><th scope="row">{{ $l['name'] }}</th><td class="mono"><bdi dir="ltr">{{ $l['quantity'] }}</bdi></td><td class="mono">{{ $fig($l['amount'], $l['currency']) }}</td>@if ($costed)<td class="mono">{{ $l['unit_cost'] === null ? 'لم تُكتب' : $fig($l['unit_cost'], $l['currency']) }}</td>@endif</tr>@endforeach</tbody></table></div></section>
@endif
@if ($doc['entry'])
<section class="sl-src" aria-labelledby="fd-h5"><h3 id="fd-h5">سطورُ القيد بعملة الدفاتر</h3><div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">الحساب</th><th scope="col">مدين</th><th scope="col">دائن</th></tr></thead>
        <tbody>@foreach ($doc['entry'] as $l)<tr><th scope="row">{{ $l['account'] }}@if ($l['party'])<br><small>{{ $l['party'] }}</small>@endif</th><td class="mono">{{ $fig($l['debit'], $l['currency']) }}</td><td class="mono">{{ $fig($l['credit'], $l['currency']) }}</td></tr>@endforeach</tbody></table></div></section>
@endif
@endsection
