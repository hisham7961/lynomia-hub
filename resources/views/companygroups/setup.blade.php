@extends('layouts.app')
@section('title', 'إعداد القوائم')
@section('content')
@php use App\Support\Group\{GroupLines, Setups}; $act = route('companygroups.setup.save', $g->id);
    $pick = fn ($kind) => collect($lines->all())->reject(fn ($l) => isset(GroupLines::MADE[$l['key']]) || ! GroupLines::fits($kind, $l['place']))->groupBy('place'); @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏢</span><div><h2>إعدادُ قوائم {{ $g->name }}</h2></div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('companygroups.statement', $g->id) }}">القوائم</a></div>
@foreach ($errors->all() as $why)<p class="sl-note bad">{{ $why }}</p>@endforeach
@if (! $mayWrite)<p class="sub">يكتب الإعدادَ من يحرّر القيود، ويرى الملّاكَ والأرصدةَ في شركاتها كلِّها.</p>@endif
<form method="POST" action="{{ $act }}">@csrf<input type="hidden" name="seen" value="{{ $s->version ?? 0 }}"><input type="hidden" name="company" value="{{ $company }}"><fieldset @disabled(! $mayWrite) class="cg-f">
<section class="sl-next" aria-labelledby="cs-p"><h3 id="cs-p">ما تختارونه</h3><p>هذه سياساتٌ محاسبية لا يختارها النظام.@if ($s) آخرُ من كتبها {{ $by }}.@endif</p>
    @if ($mayWrite)<p class="sl-note">من يكتب هذا الإعدادَ أو يضع حساباً في بندٍ لا يعتمد القوائمَ التي تُبنى عليه لفترةٍ بدأت قبل أن يكتبه، ولو كان المالك. فليبقَ من يعتمدها.</p>@endif<div class="sl-task">
    <label>عملةُ القوائم <input class="inp" name="currency" maxlength="10" required dir="ltr" placeholder="KWD" value="{{ old('currency', $s?->currency) }}"></label>
    <label>الإيراداتُ والمصروفاتُ تُترجم بـ <select class="inp" name="flow_rate" required><option value="">اختر</option>@foreach (Setups::FLOW as $k => $n)<option value="{{ $k }}" @selected(old('flow_rate', $s?->flow_rate) === $k)>{{ $n }}</option>@endforeach</select></label>
    <label>وحقوقُ الملكيّة بـ <select class="inp" name="equity_rate" required><option value="">اختر</option>@foreach (Setups::EQUITY as $k => $n)<option value="{{ $k }}" @selected(old('equity_rate', $s?->equity_rate) === $k)>{{ $n }}</option>@endforeach</select></label>
    <label class="wide">من أين هذه الاختيارات؟ <textarea class="inp" name="basis" rows="2" maxlength="500" required placeholder="سياسةٌ مكتوبة، أو قولُ المدقّق">{{ old('basis', $s?->basis) }}</textarea></label>
    @foreach ($names as $id => $n)@continue($id === $head)<label>أفي دفاتر من يملك «{{ $n }}» حسابُ استثمارٍ فيها؟ <select class="inp" name="investments[{{ $id }}]"><option value="">اختر</option>@foreach (Setups::INVESTED as $k => $v)<option value="{{ $k }}" @selected(old("investments.$id", $s->investments[$id] ?? null) === $k)>{{ $v }}</option>@endforeach</select></label>@endforeach</div></section>
<section class="sl-src" aria-labelledby="cs-a"><h3 id="cs-a">حساباتُ {{ $names[$company] }} في بنود المجموعة</h3>
    @if ($stop)<p class="wq-nil">دفترُها لا يُقرأ الآن.</p>@elseif (! $accounts)<p class="wq-nil">كلُّ حساباتها في بندِ نوعها في أودو. <a href="{{ route('companygroups.setup', [$g->id, 'company' => $company, 'all' => 1]) }}">اعرضها كلَّها</a></p>@else
    <div class="tblwrap sl-docs"><table class="tbl"><thead><tr><th scope="col">الحساب</th><th scope="col">البند</th></tr></thead><tbody>@foreach ($accounts as $key => $a)<tr><th scope="row"><bdi dir="ltr">{{ $a['code'] }}</bdi> {{ $a['name'] }}</th><td><select class="inp" name="accounts[{{ $key }}]" aria-label="بندُ {{ $a['name'] }}"><option value="">{{ $lines->of('', $a['kind']) ? 'كنوعه في أودو: ' . $lines->all()[$lines->of('', $a['kind'])]['label'] : 'لا يُعرف بندُه' }}</option>@foreach ($pick($a['kind']) as $place => $some)<optgroup label="{{ GroupLines::PLACES[$place] }}">@foreach ($some as $l)<option value="{{ $l['key'] }}" @selected(old("accounts.$key", $a['said']) === $l['key'])>{{ $l['label'] }}</option>@endforeach</optgroup>@endforeach</select></td></tr>@endforeach</tbody></table></div>
    @if (! $all)<p><a href="{{ route('companygroups.setup', [$g->id, 'company' => $company, 'all' => 1]) }}">اعرض حساباتِها كلَّها</a></p>@endif @endif
    <details class="sl-no" @if (old('line_label')) open @endif><summary class="btn ghost">زِد بنداً</summary><div class="sl-task"><label>اسمُ البند <input class="inp" name="line_label" maxlength="120" value="{{ old('line_label') }}"></label><label>قسمُه <select class="inp" name="line_place"><option value="">اختر</option>@foreach (GroupLines::PLACES as $k => $n)<option value="{{ $k }}" @selected(old('line_place') === $k)>{{ $n }}</option>@endforeach</select></label></div></details></section>
@if ($mayWrite)<button class="btn p">احفظ الإعداد</button>@endif</fieldset></form>

<form method="GET" class="sl-ask"><label>دفترُ شركة <select class="inp" name="company" data-submit-on-change>@foreach ($names as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label><label>ابحث في جهات اتصالها <input class="inp" name="q" value="{{ $words }}" maxlength="80"></label><button class="btn">اعرض</button></form>
@include('companygroups._contacts', $contacts + ['act' => $act])
@endsection
