@extends('layouts.app')
@section('title', $p['name'] . ': أين يقف العمل')
@section('content')
@php
    use App\Support\Insights\Strategy\Flow\FlowBook;
    use App\Support\Insights\Strategy\Flow\FlowDesk;
    use App\Support\Insights\Strategy\Flow\Stays;
    use App\Support\Platform\Counted;
    $n = fn (int $c) => Counted::of($c, 'record');
    $late = array_filter($p['stages'], fn (array $s) => $s['late'] > 0);
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">⏳</span><div><h2>{{ $p['name'] }}</h2><p>أين يقف العملُ فيها، وكم يبقى في كلِّ مرحلة</p></div><div class="spacer"></div>
    <a class="btn" href="{{ route('processes.index', ['company' => $company, 'days' => $days]) }}">كل العمليات</a></div>
@include('processes._ask', ['to' => route('processes.show', $p['module'])])
@error('stage')<p class="wq-say bad">{{ $message }}</p>@enderror

<section class="sl-change" aria-labelledby="fl-now"><h3 id="fl-now">يقف الآن</h3>
    <p class="sl-fig">{{ $p['standing'] ? $n($p['standing']) : 'لا شيء' }} @if ($p['late'])<small>{{ $p['late'] === $p['standing'] ? 'كلُّ ما يقف جاوز مهلتَه' : 'جاوز المهلةَ ' . $n($p['late']) }}</small>@endif</p>
    @if ($p['where'])<p>{{ $p['where'] }}</p>@endif
    <dl class="sl-counts">
        <div><dt>من فتحه إلى نهايته <small>{{ $p['whole']['count'] ? 'وسيطُ ' . $n($p['whole']['count']) . ' انتهى في المدة' : 'لم ينتهِ شيءٌ في المدة' }}{{ $p['whole']['was'] !== null ? '، كان ' . Stays::said($p['whole']['was']) : '' }}</small></dt><dd>{{ $p['whole']['median'] !== null ? Stays::said($p['whole']['median']) : ($p['whole']['count'] ? 'قليلٌ لا يُقاس' : 'غير معلوم') }}</dd></div>
        <div><dt>تحرّك من مرحلةٍ إلى مرحلة</dt><dd>{{ $p['passed'] }}</dd></div>
        <div><dt>عاد إلى مرحلةٍ خرج منها</dt><dd>{{ $p['back'] }}</dd></div></dl></section>

<section class="sl-why" aria-labelledby="fl-in"><header><h3 id="fl-in">كم يبقى في كلِّ مرحلة</h3></header>
    <p class="sub">الشريطُ كم بقي فيها نصفُ ما خرج منها في {{ FlowBook::DAYS[$days] }}، والعلامةُ مهلتُها إن حُدِّدت. الأيامُ أيامُ تقويم، ومنها العطل.</p>
    @include('processes._stages', ['stages' => $p['stages']])
    <details class="sl-table"><summary>الأرقامُ في جدول</summary><div class="tblwrap"><table><thead><tr><th scope="col">المرحلة</th><th scope="col">يقف الآن</th><th scope="col">خرج منها</th><th scope="col">الوسيط</th><th scope="col">المتوسط</th><th scope="col">الوسيط قبلها</th><th scope="col">من الوقت كلِّه</th><th scope="col">خرج في المهلة</th></tr></thead>
        <tbody>@foreach ($p['stages'] as $s)<tr><th scope="row">{{ $s['name'] }}</th><td class="mono">{{ $s['standing'] }}</td><td class="mono">{{ $s['count'] }}</td><td>{{ $s['median'] === null ? '—' : Stays::said($s['median']) }}</td><td>{{ $s['mean'] === null ? '—' : Stays::said($s['mean']) }}</td><td>{{ $s['was'] === null ? '—' : Stays::said($s['was']) . ' (' . $s['was_count'] . ')' }}</td><td>{{ $s['share'] === null ? '—' : $s['share'] . '٪' }}</td><td>{{ $s['kept'] === null ? 'بلا مهلة' : "{$s['kept']} من {$s['count']}" }}</td></tr>@endforeach</tbody></table></div></details>
    <p class="wq-nil">لا يُقال وسيطٌ لأقلَّ من {{ FlowBook::FEW }} سجلات. ولا يقول هذا لماذا وقف العمل.</p></section>

@if ($p['oldest'])<section class="sl-src" aria-labelledby="fl-old"><h3 id="fl-old">أقدمُ ما يقف</h3>
    <ul class="wq-acted">@foreach ($p['oldest'] as $o)<li><span><a href="{{ $o['url'] }}">{{ $o['title'] ?? 'سجلٌّ بلا عنوانٍ ظاهر' }}</a>@if ($o['late']) <span class="bdg wn">جاوز المهلة</span>@endif</span><small>في «{{ $o['stage'] }}» منذ {{ Stays::said($o['age']) }}</small></li>@endforeach</ul>
    @if ($late && $mayTask)<div class="wq-do">@foreach ($late as $s)<form method="POST" action="{{ route('processes.act') }}">@csrf<input type="hidden" name="do" value="task"><input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="module" value="{{ $p['module'] }}"><input type="hidden" name="stage" value="{{ $s['name'] }}"><button class="btn">افتح مهمةً لما جاوز المهلةَ في «{{ $s['name'] }}»</button></form>@endforeach</div>@endif</section>@endif

@if ($mayWrite)<section class="sl-next" id="limits"><h3>مهلةُ كلِّ مرحلة</h3><p>كم يوماً يبقى العملُ فيها على الأكثر؟ ما جاوزها يُقال إنه متأخر، ويصل من كتبها تنبيهٌ واحدٌ لكلِّ مرحلة. والمرحلةُ بلا مهلةٍ لا يتأخر فيها شيء.</p>
    <form method="POST" action="{{ route('processes.act') }}" class="sl-task">@csrf<input type="hidden" name="do" value="limits"><input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="module" value="{{ $p['module'] }}">
        @foreach ($p['stages'] as $k => $s)<label>{{ $s['name'] }} (بالأيام)<input type="hidden" name="limits[{{ $k }}][stage]" value="{{ $s['name'] }}"><input type="hidden" name="limits[{{ $k }}][was]" value="{{ $s['limit'] }}"><input class="inp mono" name="limits[{{ $k }}][days]" inputmode="numeric" maxlength="3" value="{{ old("limits.{$k}.days", $s['limit']) }}"></label>@endforeach
        <button class="btn p">احفظ المهل</button></form></section>@endif

@if ($p['unmeasured'])<section class="sl-src" aria-labelledby="fl-not"><h3 id="fl-not">ما لم يُقَس</h3><ul class="sl-notes">@foreach ($p['unmeasured'] as $x)<li>{{ $x }}</li>@endforeach</ul></section>@endif
@endsection
