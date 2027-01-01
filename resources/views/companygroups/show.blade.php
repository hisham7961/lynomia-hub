@extends('layouts.app')
@section('title', $g->name)
@section('content')
@php $act = route('companygroups.act', $g->id); $today = now()->toDateString(); @endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏢</span><div><h2>{{ $g->name }}</h2></div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('companygroups.index') }}">كلُّ المجموعات</a></div>
@if ($g->archived_at)<p class="sl-note">أُرشفت في <bdi dir="ltr">{{ $g->archived_at->toDateString() }}</bdi>: «{{ $g->archive_reason }}»</p>
    @if ($mayReopen)<form method="POST" action="{{ $act }}" class="sl-no">@csrf<button class="btn" name="do" value="reopen">أعد فتحَها</button></form>@endif
@endif

<form method="GET" class="sl-ask"><label>كما كانت في <input class="inp" type="date" name="day" value="{{ $day }}"></label><button class="btn">اعرض</button></form>
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">أعضاءُ المجموعة في {{ $day }}</caption><thead><tr><th scope="col">الشركة</th><th scope="col">في المجموعة منذ</th>@if ($interests !== null)<th scope="col">نصيبُ الأمّ</th>@endif<th scope="col">كيف تسيطر</th></tr></thead><tbody>
    @foreach ($members as $m)<tr><th scope="row">{{ $names[$m->company_id] }}@if ($m->is_head) <span class="bdg">الأمّ</span>@endif</th>
        <td><bdi dir="ltr">{{ $m->from() }}</bdi>@if ($m->to())<small class="sub cb-l">حتى <bdi dir="ltr">{{ $m->to() }}</bdi></small>@endif</td>
        @if ($interests !== null)<td>@if ($m->is_head)<span class="sub">هي</span>@elseif ($interests[$m->company_id]['percent'] !== null)<bdi dir="ltr">{{ $interests[$m->company_id]['percent'] }}%</bdi>@else<span class="bdg wn">غير معروف</span><small class="sub cb-l">{{ $interests[$m->company_id]['why'] }}</small>@endif</td>@endif
        <td>{{ $m->basis ?? '—' }}</td></tr>@endforeach</tbody></table></div>
@if ($interests === null)<p class="sub">نصيبُ الأمِّ من كلِّ شركةٍ لمن يرى «الخاصّ في الملف القانوني» في شركاتها كلِّها.</p>@endif

@if ($figures)
<section class="sl-src" aria-labelledby="cg-s"><h3 id="cg-s">قوائمُها المالية</h3>
    <form method="GET" action="{{ route('companygroups.statement', $g->id) }}" class="sl-ask"><label>من شهر <input class="inp" type="month" name="from" value="{{ now()->startOfMonth()->subDay()->format('Y-m') }}"></label><label>إلى شهر <input class="inp" type="month" name="to" value="{{ now()->startOfMonth()->subDay()->format('Y-m') }}"></label><button class="btn p">اعرضها</button></form>
    @if ($runs->isNotEmpty())<div class="tblwrap sl-docs"><table class="tbl"><thead><tr><th scope="col">الفترة</th><th scope="col">الحال</th><th scope="col">أُعدّت</th></tr></thead><tbody>
        @foreach ($runs as $r)<tr><th scope="row"><a href="{{ route('companygroups.run', $r->id) }}"><bdi dir="ltr">{{ \App\Support\Group\Statement::said($r->from(), $r->to()) }}</bdi></a></th><td><span class="bdg {{ $r->label() === 'معتمدة' ? 'ok' : 'g' }}">{{ $r->label() }}</span>@if ($marks[$r->id] ?? false) <span class="bdg bad">تبدّل ما تحتها</span>@endif</td><td><bdi dir="ltr">{{ $r->prepared_at?->toDateString() }}</bdi></td></tr>@endforeach</tbody></table></div>@if (in_array(null, $marks, true))<p class="sub">يُفحص هنا ما تحت أحدثِ {{ \App\Support\Group\Runs::MARKED }} قوائمَ معتمدة، وما قبلها حين يُفتح.</p>@endif
    @else<p class="wq-nil">لم تُرسل قوائمُ للاعتماد بعد.</p>@endif</section>
@endif

@if ($may)
<section class="sl-next" aria-labelledby="cg-e"><h3 id="cg-e">أعضاؤها</h3>
    <p class="sub">{{ \App\Support\Group\Hands::BEFORE }}</p>
    @foreach ($errors->all() as $why)<p class="sl-note bad">{{ $why }}</p>@endforeach
    @if ($joinable)<details class="sl-no" @if (old('do') === 'add') open @endif><summary class="btn">ضُمّ شركة</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf
        <label>الشركة <select class="inp" name="company" required><option value="">اختر</option>@foreach ($joinable as $id => $n)<option value="{{ $id }}" @selected(old('do') === 'add' && old('company') === (string) $id)>{{ $n }}</option>@endforeach</select></label>
        <label>أوّلُ يومٍ لها في المجموعة <input class="inp" type="date" name="from" required value="{{ old('do') === 'add' ? old('from') : '' }}"></label>
        <label class="wide">كيف تسيطر عليها المجموعة؟ <textarea class="inp" name="basis" rows="2" maxlength="300" required>{{ old('do') === 'add' ? old('basis') : '' }}</textarea></label><button class="btn p" name="do" value="add">ضُمَّها</button></form></details>@endif
    @php $live = $members->concat($other)->where('is_head', false)->unique('id'); @endphp
    @if ($live->whereNull('to_day')->isNotEmpty())<details class="sl-no" @if (old('do') === 'end') open @endif><summary class="btn ghost">خرجت شركة</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf
        <label>الشركة <select class="inp" name="member" required>@foreach ($live->whereNull('to_day') as $m)<option value="{{ $m->id }}" @selected(old('do') === 'end' && old('member') === (string) $m->id)>{{ $names[$m->company_id] }}</option>@endforeach</select></label>
        <label>آخرُ يومٍ لها <input class="inp" type="date" name="to" required value="{{ old('do') === 'end' ? old('to') : '' }}"></label><label class="wide">لماذا؟ <textarea class="inp" name="reason" rows="2" maxlength="300" required>{{ old('do') === 'end' ? old('reason') : '' }}</textarea></label><button class="btn" name="do" value="end">أنهِ عضويّتَها</button></form></details>@endif
    @if ($live->count() > 1)<details class="sl-no" @if (old('do') === 'withdraw') open @endif><summary class="btn ghost">ضُمّت شركةٌ خطأً</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf
        <label>العضوية <select class="inp" name="member" required>@foreach ($live as $m)<option value="{{ $m->id }}" @selected(old('do') === 'withdraw' && old('member') === (string) $m->id)>{{ $names[$m->company_id] }}، منذ {{ $m->from() }}</option>@endforeach</select></label>
        <label class="wide">ما الخطأ؟ <textarea class="inp" name="reason" rows="2" maxlength="300" required>{{ old('do') === 'withdraw' ? old('reason') : '' }}</textarea></label><button class="btn" name="do" value="withdraw">اسحبها</button></form></details>@endif
    <details class="sl-no" @if (old('do') === 'rename') open @endif><summary class="btn ghost">غيّر الاسم</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf<label>الاسم <input class="inp" name="name" maxlength="120" required value="{{ $g->name }}"></label><button class="btn" name="do" value="rename">احفظ</button></form></details>
    <details class="sl-no" @if (old('do') === 'archive') open @endif><summary class="btn ghost">أرشف المجموعة</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf<label class="wide">لماذا؟ <textarea class="inp" name="reason" rows="2" maxlength="300" required>{{ old('do') === 'archive' ? old('reason') : '' }}</textarea></label><button class="btn" name="do" value="archive">أرشفها</button></form></details>
    @if ($other->isNotEmpty())<p class="sub">كانت فيها أو تدخلها لاحقاً: @foreach ($other as $m){{ $names[$m->company_id] }} (<bdi dir="ltr">{{ $m->from() }}</bdi>@if ($m->to()) — <bdi dir="ltr">{{ $m->to() }}</bdi>@endif)@if (! $loop->last)، @endif @endforeach</p>@endif
</section>
@endif
@endsection
