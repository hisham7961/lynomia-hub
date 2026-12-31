@extends('layouts.app')
@section('title', 'بنود ' . $s['contract']['title'])
@section('content')
@php
    use App\Support\Law\Terms\TermDesk;
    $id = $s['contract']['id'];
    $act = route('terms.act', $id);
    $live = array_values(array_filter($s['terms'], fn ($t) => $t['state'] === 'verified'));
    $wait = array_values(array_filter($s['terms'], fn ($t) => $t['state'] === 'waiting'));
    $past = array_values(array_filter($s['terms'], fn ($t) => ! in_array($t['state'], ['verified', 'waiting'], true)));
    $parts = array_values(array_filter($live, fn ($t) => $t['kind'] === 'instalment'));
    $labels = array_column($s['terms'], 'label', 'id');
    $late = array_filter($s['findings'], fn ($f) => $f['key'] === 'not_invoiced') !== [];
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('contracts')['color'] }}"><span class="lx-ico">📑</span><div><h2>بنود {{ $s['contract']['title'] }}</h2>@if ($s['contract']['party'])<p class="sub">{{ $s['contract']['party'] }}</p>@endif</div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('m.show', ['contracts', $id]) }}">العقد</a><a class="btn ghost sm" href="{{ route('terms.index', ['company' => $s['contract']['company']]) }}">كلُّ العقود</a></div>
@if ($errors->any())<p class="sl-note bad" role="alert">{{ $errors->first() }}</p>@endif

@if ($s['findings'])
<section class="sl-next" aria-labelledby="tr-f"><h3 id="tr-f">ما لا يطابق العقد</h3>
    <ul class="tr-l">@foreach ($s['findings'] as $f)<li><span>{{ $f['say'] }}@if ($f['expected_text'])<small class="sub">{{ $f['key'] === 'unpaid' ? 'الفاتورة' : 'في العقد' }} <bdi dir="ltr">{{ $f['expected_text'] }}</bdi>، {{ ['unpaid' => 'المدفوع', 'record' => 'في السجلّ', 'parts' => 'المجموع'][$f['key']] ?? 'المفوتر' }} <bdi dir="ltr">{{ $f['actual_text'] }}</bdi></small>@endif</span>
        <b>@if ($f['difference_text'])<bdi dir="ltr">{{ $f['difference_text'] }}</bdi>@elseif ($f['days']){{ \App\Support\Platform\Counted::of($f['days'], 'day') }}@endif</b></li>@endforeach</ul>
    @if ($late && $s['offered'])<p class="sl-note">لهذا العقد مستنداتٌ محتملةٌ لم تُربط. اربط ما يخصّه منها قبل أن تعدّ الدفعةَ غيرَ مفوترة.</p>@endif
</section>
@elseif ($live)<p class="sl-sum"><span>{{ $s['gaps'] ? 'لا فرقَ فيما يُعرف.' : 'ما وقع يطابق البنود.' }}</span></p>
@endif
@if ($s['gaps'])<details class="wq-more" @if (! $s['findings']) open @endif><summary>ما لا يُعرف ({{ count($s['gaps']) }})</summary><ul class="sl-notes">@foreach ($s['gaps'] as $g)<li>{{ $g['say'] }}.</li>@endforeach</ul></details>@endif

@foreach ([['ينتظر التحقّق', $wait], ['البنود', $live]] as [$head, $list])
@if ($list)<section aria-label="{{ $head }}"><h3>{{ $head }}</h3>
@foreach ($list as $t)
<article class="sl-next tr-t" id="t-{{ $t['id'] }}"><h3>{{ $t['label'] }} <span class="bdg {{ $t['state'] === 'verified' ? 'ok' : 'g' }}">{{ $t['kind_label'] }}</span></h3>
    <p>@if ($t['amount_text'])<b><bdi dir="ltr">{{ $t['amount_text'] }}</bdi></b> <small class="sub">{{ $t['tax_label'] }}</small>@endif @if ($t['days'] !== null)<b>{{ $t['days'] ? \App\Support\Platform\Counted::of($t['days'], 'day') . ' من تاريخ الفاتورة' : 'السدادُ يومَ الفاتورة' }}</b>@endif @if ($t['due_on']) في <bdi dir="ltr">{{ $t['due_on'] }}</bdi>@elseif ($t['kind'] === 'instalment') <small class="sub">بلا موعدٍ مكتوب</small>@endif @if ($t['invoiced'] !== null)<small class="sub tr-in">فُوتر <bdi dir="ltr">{{ $t['invoiced'] }}</bdi></small>@endif</p>
    <blockquote class="tr-q">«{{ $t['quote'] }}»</blockquote>
    <small class="sub"><a href="{{ route('att.view', $t['file']['id']) }}">{{ $t['file']['name'] }}</a>@if ($t['page'])، صفحة {{ $t['page'] }}@endif. كتبه {{ $t['written_by'] ?? 'غيرُ معروف' }}@if ($t['decided_by'])، وتحقّق منه {{ $t['decided_by'] }}@endif</small>
    @if (! $t['is_matched'])<p class="sl-note">نُقل المقطعُ بيدٍ ولم يُطابَق آلياً. اقرأه في الملفّ.</p>@endif
    @if ($t['lacks'])<p class="sl-note">ليس في المقطع كما كُتب: {{ implode('، ', $t['lacks']) }}.</p>@endif
    @if (! $t['file']['is_whole'])<p class="sl-note bad">الملفُّ الذي أُخذ منه حُذف أو تبدّل.</p>@endif
    @if ($t['state'] === 'waiting' && $t['replaces'] && isset($labels[$t['replaces']]))<p class="sub">يستبدل «{{ $labels[$t['replaces']] }}».</p>@endif
    @if ($s['may'])<div class="wq-do">
        @if ($t['may_verify'])<form method="POST" action="{{ $act }}">@csrf<input type="hidden" name="term" value="{{ $t['id'] }}"><button class="btn p" name="do" value="verify">تحقّقتُ منه في الملفّ</button></form>@elseif ($t['why'])<p class="sub">{{ $t['why'] }}.</p>@endif
        <details class="sl-no"><summary class="btn ghost sm">{{ $t['state'] === 'waiting' ? 'رُدّه' : 'أنهِه' }}</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="term" value="{{ $t['id'] }}"><label class="wide">السبب <input class="inp" name="reason" maxlength="300" required></label><button class="btn" name="do" value="{{ $t['state'] === 'waiting' ? 'drop' : 'end' }}">{{ $t['state'] === 'waiting' ? 'رُدّ البند' : 'أنهِ البند' }}</button></form></details>
    </div>@endif
</article>
@endforeach</section>@endif
@endforeach
@if (! $live && ! $wait)@include('partials.empty', ['art' => 'docs', 'text' => $s['may'] ? 'لا بنودَ مكتوبةً لهذا العقد.' . ($s['files'] ? '' : ' أرفق ملفَّ العقد به أوّلاً: كلُّ بندٍ يُكتب بمقطعه.') : 'لا بنودَ مكتوبةً لهذا العقد.'])@endif

@if ($live && $s['reads_invoices'])
<section class="wq-box" aria-labelledby="tr-i"><h4 id="tr-i">{{ $s['side'] }} المربوطةُ بالعقد</h4>
@if ($s['links'])<ul class="tr-l">@foreach ($s['links'] as $l)<li><span>@if ($l['doc'])@if ($l['doc']['url'])<a href="{{ $l['doc']['url'] }}"><bdi>{{ $l['doc']['no'] }}</bdi></a>@else<bdi>{{ $l['doc']['no'] }}</bdi>@endif <small class="sub">{{ $l['doc']['day'] ?? 'بلا تاريخ' }}، {{ $l['term'] ? $labels[$l['term']] : 'من العقد كلِّه' }}@if ($l['void']). لا تُحسب: {{ $l['void'] }}@endif</small>@else<small class="sub">فاتورةٌ لا تظهر لحسابك</small>@endif</span>
    <b>@if ($l['doc'])<bdi dir="ltr">{{ $l['doc']['total'] }}</bdi>@endif</b>@if ($s['may_link'] && $l['doc'])<form method="POST" action="{{ $act }}">@csrf<input type="hidden" name="link" value="{{ $l['id'] }}"><button class="btn ghost sm" name="do" value="unlink">فُكّ الربط</button></form>@endif</li>@endforeach</ul>
@else<p class="wq-nil">لم تُربط به فاتورة.</p>@endif
@if ($s['may_link'] && $s['offered'])
@if (count($s['offered']) === \App\Support\Law\Terms\TermInvoices::OFFERED)<p class="wq-nil">تُعرض أحدثُ {{ count($s['offered']) }} فاتورة.</p>@endif
<form method="POST" action="{{ $act }}" class="wq-invite">@csrf<label>الفاتورة<select class="inp" name="document" required><option value="">اختر</option>@foreach ($s['offered'] as $d)<option value="{{ $d['id'] }}" @selected(old('document') === $d['id'])>{{ $d['no'] }}، {{ $d['total'] }}@if ($d['day'])، {{ $d['day'] }}@endif</option>@endforeach</select></label>
    <label>من أيِّ دفعة<select class="inp" name="term"><option value="">من العقد كلِّه</option>@foreach ($parts as $t)<option value="{{ $t['id'] }}" @selected(old('term') === $t['id'])>{{ $t['label'] }}</option>@endforeach</select></label><button class="btn" name="do" value="link">اربط</button></form>
@endif</section>
@endif

@if ($s['may'] && $s['files'])
<details class="wq-more" id="write" @if (old('quote') !== null || ! $s['terms']) open @endif><summary>اكتب بنداً</summary>
<form method="POST" action="{{ $act }}" class="sl-task tr-w">@csrf
    <label>النوع <select class="inp" name="kind">@foreach (TermDesk::KINDS as $k => $n)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $n }}</option>@endforeach</select></label>
    <label>اسمُه <input class="inp" name="label" maxlength="200" required value="{{ hub_str(old('label')) }}" placeholder="الدفعة الثانية"></label>
    <label class="wide">نصُّه في العقد <textarea class="inp" name="quote" rows="4" maxlength="2000" required>{{ hub_str(old('quote')) }}</textarea></label>
    <label>الملفّ <select class="inp" name="file">@foreach ($s['files'] as $a)<option value="{{ $a['id'] }}" @selected(old('file') === $a['id'])>{{ $a['name'] }}</option>@endforeach</select></label>
    <label>الصفحة <input class="inp" name="page" inputmode="numeric" maxlength="4" value="{{ hub_str(old('page')) }}"></label>
    <label class="tr-money">المبلغ <input class="inp" name="amount" inputmode="decimal" maxlength="20" value="{{ hub_str(old('amount')) }}"></label>
    <label class="tr-money">العملة <select class="inp" name="currency"><option value="">اختر</option>@foreach (TermDesk::CURRENCIES as $k)<option value="{{ $k }}" @selected(old('currency') === $k)>{{ $k }}</option>@endforeach</select></label>
    <label class="tr-money">الضريبة <select class="inp" name="tax"><option value="">لا يقولها العقد</option>@foreach (TermDesk::TAX as $k => $n)<option value="{{ $k }}" @selected(old('tax') === $k)>{{ $n }}</option>@endforeach</select></label>
    <label class="tr-day">الموعد <input class="inp" type="date" name="due_on" value="{{ hub_str(old('due_on')) }}"></label>
    <label class="tr-days">المهلةُ بالأيام <input class="inp" name="days" inputmode="numeric" maxlength="3" value="{{ hub_str(old('days')) }}"></label>
    @if ($live)<label>يستبدل <select class="inp" name="replaces"><option value="">لا شيء، بندٌ جديد</option>@foreach ($live as $t)<option value="{{ $t['id'] }}" @selected(old('replaces') === $t['id'])>{{ $t['label'] }}</option>@endforeach</select></label>@endif
    <label class="chk wide"><input type="checkbox" name="by_hand" value="1" @checked(old('by_hand') === '1')> نقلتُ المقطعَ بيدي من ملفٍّ لا يُنسخ نصُّه</label>
    <button class="btn p" name="do" value="write">احفظ البند</button></form></details>
@endif

@if ($past)<details class="wq-more"><summary>بنودٌ سابقة ({{ count($past) }})</summary><ul class="sl-notes">@foreach ($past as $t)<li>{{ $t['label'] }}@if ($t['amount_text']) <bdi dir="ltr">{{ $t['amount_text'] }}</bdi>@endif: {{ $t['state_label'] }}@if ($t['closed_by'])، {{ $t['closed_by'] }}@endif @if ($t['closed_reason'])«{{ $t['closed_reason'] }}»@endif</li>@endforeach</ul></details>@endif
<ul class="sl-notes"><li>المقابلةُ ممّا تراه من بنودٍ وفواتير، وتُحسب كلَّ مرّة. لا تُنشأ فاتورةٌ ولا تُعدَّل.</li></ul>
@endsection
