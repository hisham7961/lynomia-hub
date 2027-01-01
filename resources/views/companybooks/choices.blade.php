@extends('layouts.app')
@section('title', \App\Support\Insights\Books\Choices\ChoiceDesk::TITLES[$of])
@section('content')
@php
    $titles = \App\Support\Insights\Books\Choices\ChoiceDesk::TITLES; $max = \App\Support\Insights\Books\Choices\ChoiceDesk::NOTE_MAX; $act = route('companybooks.choices.act'); $tax = $of === 'tax';
    $on = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('Y-m-d') : '';
@endphp
@include('companybooks._head', ['title' => $titles[$of], 'sub' => 'يختار محاسبٌ ويعتمد شخصٌ ثانٍ. ولا يُكتب شيءٌ في أودو', 'ask' => false, 'f' => ['period' => ''], 'back' => route('companybooks.index', array_filter(['company' => $pick]))])
@if (count($tabs) > 1)<nav class="tabs" aria-label="القسم">@foreach ($tabs as $t)<a class="tab {{ $t === $of ? 'on' : '' }}" @if ($t === $of) aria-current="page" @endif href="{{ route('companybooks.choices', array_filter(['of' => $t, 'company' => $pick])) }}">{{ $titles[$t] }}</a>@endforeach</nav>@endif
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لم يُفعَّل «' . $titles[$of] . '» لشركةٍ بعد. فعّله من لوح القدرات، ويلزمه «دفاتر أودو المستوردة».' : 'لا يُفتح لك «' . $titles[$of] . '» في أيٍّ من شركاتك. التفعيلُ للمالك.'])
@else
@if (count($companies) > 1)<form method="GET" action="{{ route('companybooks.choices') }}" class="sl-ask" aria-label="اختيار الشركة"><input type="hidden" name="of" value="{{ $of }}">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $pick)>{{ $n }}</option>@endforeach</select></label><button class="btn">عرض</button></form>@endif
@if ($s['stop'])<p class="sl-note bad">{{ $s['stop'] }}.</p>
@else
<p class="sl-sum">@if ($s['waiting'])<b>{{ $s['waiting'] }}</b> <span>ينتظر شخصاً ثانياً.</span> @endif @if ($tax)@if ($s['unsaid'])<b>{{ $s['unsaid'] }}</b> <span>بلا تصنيف.</span>@elseif (! $s['waiting'] && $s['rows'])<span>كلُّ الضرائب مصنَّفة.</span>@endif
    @elseif (! $s['rows'])<span>لم يُحدَّد حسابٌ بعد، فحركةُ النقد تقسم الحسابات بأنواعها في أودو.</span>@endif</p>
@unless ($s['can']['ask'])<p class="sl-note">الاختيارُ لمن يحرّر القيودَ في Hub.</p>@endunless
@if (! $tax && $s['can']['ask'] && $s['rest'])
<section class="sl-next" aria-labelledby="bc-a"><h3 id="bc-a">حدّد حساباً</h3><p class="sub">ينتقل بعد الاعتماد إلى قسمه في «حركة النقد»، ولا يتبدّل صافيها.</p>
    <form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="company" value="{{ $pick }}"><input type="hidden" name="of" value="{{ $of }}">
        <label>الحساب <select class="inp" name="key" required><option value="">اختر الحساب</option>@foreach ($s['rest'] as $x)<option value="{{ $x['key'] }}" @selected(old('key') === $x['key'])>{{ $x['label'] }}</option>@endforeach</select></label>
        <label>ما هو؟ <select class="inp" name="choice" required><option value="">اختر</option>@foreach ($s['choices'] as $k => $n)<option value="{{ $k }}" @selected(old('choice') === $k)>{{ $n }}</option>@endforeach</select></label>
        <label class="wide">ملاحظة، إن شئت <input class="inp" name="text" maxlength="{{ $max }}" value="{{ old('text') }}"></label>
        <button class="btn p" name="do" value="ask">أرسل للاعتماد</button></form></section>
@endif
@if (! $s['rows'])
    @if ($tax)@include('partials.empty', ['text' => 'لا ضرائبَ في أودو لهذه الشركة.'])@endif
@else
<div class="tblwrap sl-docs"><table class="tbl bk-kinds"><caption class="vh">{{ $titles[$of] }}، ما ينتظر أوّلاً</caption>
    <thead><tr><th scope="col">{{ $tax ? 'الضريبة' : 'الحساب' }}</th>@if ($tax)<th scope="col">المسجَّل @if ($cur)({{ $cur }})@endif</th><th scope="col">بنسبتها</th>@endif<th scope="col">{{ $tax ? 'التصنيف' : 'الدور' }}</th></tr></thead>
    <tbody>@foreach ($s['rows'] as $x)<tr>
        <th scope="row">@if ($x['code'])<span class="mono">{{ $x['code'] }}</span> @endif{{ $x['name'] }} <small class="sub">{{ $x['facts'] }}</small></th>
        @if ($tax)@php $r = $recorded[$x['key']] ?? null; @endphp
        <td class="mono">@if ($r){{ $fig($r['recorded']) }}@elseif ($period)<span class="nil">لا شيء</span>@else<span class="nil">غير معلوم</span>@endif</td>
        <td>@if ($r && $r['why'])<small class="sub">لا تُقابَل: {{ $r['why'] }}</small>@elseif ($r)<span class="mono">{{ $fig((string) $r['expected']) }}</span>@if ($r['off'])<small class="sub">الفرق <bdi class="mono" dir="ltr">{{ $r['difference'] }}</bdi>، في {{ $r['off'] }} من {{ $r['count'] }}</small>@endif
            @else<span class="nil">—</span>@endif</td>@endif
        <td>@if ($x['choice_label'] && $x['choice'])<b>{{ $x['choice_label'] }}</b> <small class="sub">اختاره {{ $x['confirmed']['by'] }} واعتمده {{ $x['confirmed']['second'] }}، {{ $on($x['confirmed']['second_at']) }}</small>@if ($x['confirmed']['note'])<small class="sub">{{ $x['confirmed']['note'] }}</small>@endif
            @elseif ($x['asked'])@elseif ($x['allowed'])<span class="bdg wn">غير مصنَّف</span>@else<small class="sub">لا يُصنَّف</small>@endif
            @if ($x['lapsed'])<small class="sub">كان «{{ $x['lapsed'] }}»، ثم تبدّل في أودو فسقط. اختر من جديد.</small>@endif
            @if ($a = $x['asked'])
                <p><span class="bdg b">{{ $a['label'] }}</span> <small class="sub">اقترحه {{ $a['by'] }}، {{ $on($a['at']) }}@if ($a['note']): «{{ $a['note'] }}»@endif</small></p>
                @if ($a['why'] && $s['can']['decide'])<small class="sub">{{ $a['why'] }}.</small>@endif
                <form method="POST" action="{{ $act }}" class="bk-yes">@csrf<input type="hidden" name="company" value="{{ $pick }}"><input type="hidden" name="of" value="{{ $of }}"><input type="hidden" name="id" value="{{ $a['id'] }}">
                    @if ($a['confirm'])<button class="btn p sm" name="do" value="confirm">اعتمد</button>@endif
                    @if ($a['withdraw'])<button class="btn ghost sm" name="do" value="withdraw">اسحب اقتراحي</button>@endif</form>
                @if ($a['refuse'])<details class="bk-say"><summary>ارفض</summary><form method="POST" action="{{ $act }}">@csrf<input type="hidden" name="company" value="{{ $pick }}"><input type="hidden" name="of" value="{{ $of }}"><input type="hidden" name="id" value="{{ $a['id'] }}">
                    <label><span class="vh">سببُ الرفض</span><input class="inp" name="text" maxlength="{{ $max }}" placeholder="السبب" required></label><button class="btn sm" name="do" value="refuse">ارفض</button></form></details>@endif
            @elseif ($s['can']['ask'] && ($x['allowed'] || $x['choice']))
            <details class="bk-say"><summary>{{ $x['choice'] ? 'غيّره' : 'صنّفه' }}</summary><form method="POST" action="{{ $act }}">@csrf<input type="hidden" name="company" value="{{ $pick }}"><input type="hidden" name="of" value="{{ $of }}"><input type="hidden" name="key" value="{{ $x['key'] }}">
                <label><span class="vh">{{ $tax ? 'تصنيف' : 'دور' }} {{ $x['name'] }}</span><select class="inp" name="choice" required><option value="">اختر</option>@foreach ($x['allowed'] as $k)@continue($k === $x['choice'])<option value="{{ $k }}">{{ $s['choices'][$k] }}</option>@endforeach @if ($x['choice'])<option value="none">بلا تصنيف</option>@endif</select></label>
                <label><span class="vh">ملاحظة</span><input class="inp" name="text" maxlength="{{ $max }}" placeholder="ملاحظة، إن شئت"></label><button class="btn sm" name="do" value="ask">أرسل للاعتماد</button></form></details>
            @endif</td></tr>@endforeach</tbody></table></div>
@endif
@if ($means)<section class="sl-src" aria-labelledby="bc-h"><h3 id="bc-h">ما يدخل في كلِّ دور</h3><dl>@foreach ($means as $k => $n)<div><dt>{{ $s['choices'][$k] }}</dt><dd>{{ $n }}.</dd></div>@endforeach</dl></section>@endif
@if ($kinds)<section class="sl-src" aria-labelledby="bc-k"><h3 id="bc-k">المسجَّل بتصنيفه</h3><dl>@foreach ($kinds as $n => $v)<div><dt>{{ $n }}</dt><dd class="mono">{{ $fig($v) }}</dd></div>@endforeach</dl></section>@endif
@if ($tax)<ul class="sl-notes">@if ($period)<li>المسجَّلُ من فواتيرَ وإشعاراتٍ مرحّلةٍ من {{ $period['from'] }} إلى {{ $period['to'] }}، و«بنسبتها» أساسُها في أودو بنسبة اليوم. نسبةٌ تبدّلت بعد الفاتورة تُحدث فرقاً وليس خطأً.</li>@else<li>المسجَّلُ غيرُ معلوم: لم يكتمل استيرادُ الدفتر بأسماء الضرائب.</li>@endif<li>الفرقُ يُعرض ولا يُصحَّح هنا. وهذا تصنيفٌ للمراجعة لا إقرارٌ ضريبيّ.</li></ul>@endif
@endif
@endif
@endsection
