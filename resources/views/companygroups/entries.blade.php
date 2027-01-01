@extends('layouts.app')
@section('title', 'قيود المجموعة')
@section('content')
@php use App\Support\Group\{Entries, Statement}; [$a, $b] = Statement::months($from, $to); $act = route('companygroups.entries.write', $g->id); $labels = array_column($lines->all(), 'label', 'key'); @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏢</span><div><h2>قيودُ {{ $g->name }}، <bdi dir="ltr">{{ Statement::said($from, $to) }}</bdi></h2><p>ما لا تقوله الدفاترُ وحدَها، كاستبعاد استثمار الأمّ. لا تدخل دفترَ شركة.</p></div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('companygroups.statement', [$g->id, 'from' => $a, 'to' => $b]) }}">القوائم</a></div>
@foreach ($errors->all() as $why)<p class="sl-note bad">{{ $why }}</p>@endforeach
@forelse ($rows as $e)
    @if ($e->withdrawn_at)<p class="sub">سُحب «{{ $e->title }}» في <bdi dir="ltr">{{ $e->withdrawn_at->toDateString() }}</bdi>: {{ $e->withdraw_reason }}</p>
    @else @include('companygroups._entry', ['e' => ['title' => $e->title, 'kind' => $e->kind, 'subject' => $e->subject_id, 'standing' => $e->to() === null, 'carried' => $e->to() !== null && $e->to() < $from, 'from' => $e->from(), 'to' => $e->to(), 'lines' => $e->lines, 'note' => $e->note, 'document' => $e->document_id], 'title' => $titles[$e->document_id] ?? null, 'names' => $all])
        @if (isset($gone[$e->id]))<p class="sl-note">{{ $gone[$e->id] ? 'خرج من هذه الفترة مع شركته، ويبقى في ما قبل خروجها. وإن عادت فلها قيدُها.' : 'فيه شركةٌ ليست في هذه الفترة أو خرجت وعادت بعده، فلا تكتمل القوائم. اسحبه واكتبه لكلِّ شركتين وحدَهما.' }}</p>@endif
        <p class="sub">كتبه {{ $people[$e->made_by] ?? 'حسابٌ حُذف' }}، <bdi dir="ltr">{{ $e->created_at?->toDateString() }}</bdi></p>
        @if ($mayWrite)<details class="sl-no"><summary class="btn ghost sm">اسحبه</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="from" value="{{ $a }}"><input type="hidden" name="to" value="{{ $b }}"><input type="hidden" name="entry" value="{{ $e->id }}"><label class="wide">لماذا؟ <textarea class="inp" name="reason" rows="2" maxlength="300" required></textarea></label><button class="btn" name="do" value="withdraw">اسحب القيد</button></form></details>@endif @endif
@empty<p class="wq-nil">لا قيدَ لهذه الفترة.</p>@endforelse

@if ($mayWrite)<section class="sl-next" aria-labelledby="ce-n"><h3 id="ce-n">اكتب قيداً</h3>
<form method="POST" action="{{ $act }}">@csrf<input type="hidden" name="from" value="{{ $a }}"><input type="hidden" name="to" value="{{ $b }}"><div class="sl-task">
    <label>نوعُه <select class="inp" name="kind" required><option value="">اختر</option>@foreach (Entries::KINDS as $k => $n)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $n }}</option>@endforeach</select></label>
    <label>الشركةُ المستثمَرُ فيها <select class="inp" name="subject"><option value="">لغير الاستثمار</option>@foreach ($names as $id => $n)<option value="{{ $id }}" @selected(old('subject') === $id)>{{ $n }}</option>@endforeach</select></label>
    <label class="wide">ما هو؟ <input class="inp" name="title" maxlength="200" required value="{{ old('title') }}"></label></div>
    <div class="tblwrap sl-docs"><table class="tbl"><thead><tr><th scope="col">البند</th><th scope="col">يخصّ شركة</th><th scope="col">مدين</th><th scope="col">دائن</th></tr></thead><tbody>@for ($i = 0; $i < 6; $i++)<tr><td><select class="inp" name="lines[{{ $i }}][line]" aria-label="بندُ السطر {{ $i + 1 }}"><option value="">—</option>@foreach (collect($lines->open())->groupBy('place') as $place => $some)<optgroup label="{{ \App\Support\Group\GroupLines::PLACES[$place] }}">@foreach ($some as $l)<option value="{{ $l['key'] }}" @selected(old("lines.$i.line") === $l['key'])>{{ $l['label'] }}</option>@endforeach</optgroup>@endforeach</select></td>
        <td><select class="inp" name="lines[{{ $i }}][company]" aria-label="شركةُ السطر {{ $i + 1 }}"><option value="">أيُّ شركة؟</option>@foreach ($names as $id => $n)<option value="{{ $id }}" @selected(old("lines.$i.company") === $id)>{{ $n }}</option>@endforeach</select></td>
        @foreach (['debit' => 'مدينُ', 'credit' => 'دائنُ'] as $k => $n)<td><input class="inp" name="lines[{{ $i }}][{{ $k }}]" inputmode="decimal" dir="ltr" aria-label="{{ $n }} السطر {{ $i + 1 }}" value="{{ old("lines.$i.$k") }}"></td>@endforeach</tr>@endfor</tbody></table></div>
    <div class="sl-task"><label class="wide">الدليل <textarea class="inp" name="note" rows="2" maxlength="1000" placeholder="من أين جاء المبلغ؟">{{ old('note') }}</textarea></label>
    @if ($papers)<label>ومستندُه <select class="inp" name="document"><option value="">بلا مستند</option>@foreach ($papers as $id => $n)<option value="{{ $id }}" @selected(old('document') === $id)>{{ $n }}</option>@endforeach</select></label>@endif
    <label class="wide"><span><input type="checkbox" name="standing" value="1" @checked(old('standing'))> هو قائمٌ من هذه الفترة فصاعداً، كاستبعاد الاستثمار (الميزانيةُ وحدَها)</span></label><button class="btn p">اكتب القيد</button></div></form>
<p class="sub">المبالغُ بعملة القوائم ({{ $s->currency }}). وقل لأيِّ شركةٍ كلُّ سطر: منه نصيبُ غير المسيطرين. والقيدُ الذي فيه حقوقُ ملكيّة {{ \App\Support\Group\Falls::MOST }} سطراً على الأكثر. ومن كتب قيداً أو سحبه لا يعتمد القوائمَ التي يدخلها.</p></section>
@elseif (! $s)<p class="sl-note"><a href="{{ route('companygroups.setup', $g->id) }}">اكتب إعدادَ القوائم</a> أوّلاً: منه عملتُها وبنودُها.</p>@endif
@endsection
