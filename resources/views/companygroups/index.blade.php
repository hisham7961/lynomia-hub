@extends('layouts.app')
@section('title', 'مجموعات الشركات')
@section('content')
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏢</span><div><h2>مجموعات الشركات</h2><p>شركةٌ أمٌّ والشركاتُ التي تسيطر عليها، وقوائمُها المالية مجتمعة.</p></div></div>
@if (! $any)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'فعّل «مجموعات الشركات» لكلِّ شركةٍ في المجموعة من لوح القدرات، ثم ابدأ من هنا.' : 'لم تُفعَّل المجموعاتُ لشركاتك بعد. التفعيلُ للمالك.'])
@else
@if ($groups->isNotEmpty())
<div class="tblwrap sl-docs"><table class="tbl"><thead><tr><th scope="col">المجموعة</th><th scope="col">الأمّ</th><th scope="col">معها</th>@if ($last)<th scope="col">آخرُ قوائمَ معتمدة</th>@endif</tr></thead><tbody>
    @foreach ($groups as $g)<tr><th scope="row"><a href="{{ route('companygroups.show', $g->id) }}">{{ $g->name }}</a></th>
        @foreach ([true, false] as $head)<td>@foreach ($g->members->where('is_head', $head) as $m)<span class="cb-l">{{ $names[$m->company_id] }}</span>@endforeach</td>@endforeach
        @if ($last)<td>@if ($x = $last[$g->id] ?? null)<a href="{{ route('companygroups.run', $x['run']->id) }}"><bdi dir="ltr">{{ \App\Support\Group\Statement::said($x['run']->from(), $x['run']->to()) }}</bdi></a>@if ($x['touched']) <span class="bdg bad">تبدّل ما تحتها</span>@endif @else—@endif</td>@endif</tr>@endforeach</tbody></table></div>
@else
    @include('partials.empty', ['art' => 'empty', 'text' => $companies ? 'لا مجموعةَ بعد. ابدأها بالشركة الأمّ ومن معها.' : 'لا مجموعةَ تصل إلى شركاتها كلِّها.'])
@endif

@if (count($companies) > 1)
<section class="sl-next" aria-labelledby="cg-n"><h3 id="cg-n">ابدأ مجموعة</h3>
    <form method="POST" action="{{ route('companygroups.store') }}" class="sl-task">@csrf
        <label>اسمُ المجموعة <input class="inp" name="name" maxlength="120" required value="{{ old('name') }}">@error('name')<small class="err">{{ $message }}</small>@enderror</label>
        <label>الشركةُ الأمّ <select class="inp" name="head" required><option value="">اختر</option>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected(old('head') === $id)>{{ $n }}</option>@endforeach</select>@error('head')<small class="err">{{ $message }}</small>@enderror</label>
        <label>أوّلُ يومٍ للمجموعة <input class="inp" type="date" name="from" required value="{{ old('from') }}">@error('from')<small class="err">{{ $message }}</small>@enderror</label>
        <fieldset class="wide cg-f cg-p"><legend>الشركاتُ التي تسيطر عليها</legend>@foreach ($companies as $id => $n)<label><input type="checkbox" name="members[]" value="{{ $id }}" @checked(in_array($id, (array) old('members', []), true))> {{ $n }}</label>@endforeach @error('members')<small class="err">{{ $message }}</small>@enderror</fieldset>
        <label class="wide">كيف تسيطر عليها؟ <textarea class="inp" name="basis" rows="2" maxlength="300" required placeholder="مثلاً: تملك أغلبَ أصواتها وتعيّن مديرها">{{ old('basis') }}</textarea>@error('basis')<small class="err">{{ $message }}</small>@enderror</label>
        <button class="btn p">أنشئ المجموعة</button></form>
    <p class="sub">نِسبُ الملكية تُقرأ من سجلِّ الملّاك في الملفّ القانونيّ، فلا تُكتب هنا. وشركةٌ تملكون فيها ولا تسيطرون عليها لا تُضمّ. {{ \App\Support\Group\Hands::BEFORE }}</p></section>
@endif
@if ($archived->isNotEmpty())<details class="sl-no"><summary class="btn ghost">المؤرشفة</summary><ul class="wq-acted">@foreach ($archived as $g)<li><a href="{{ route('companygroups.show', $g->id) }}">{{ $g->name }}</a></li>@endforeach</ul></details>@endif
@endif
@foreach ($shut as $name => $off)<p class="sl-note">مجموعةُ «{{ $name }}» لا تُفتح لأحد: القدرةُ مطفأةٌ لـ{{ implode('، ', $off) }}.</p>@endforeach
<ul class="sl-notes"><li>لا يرى المجموعةَ ولا اسمَها إلا من يصل إلى شركاتها كلِّها.</li></ul>
@endsection
