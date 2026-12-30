@extends('layouts.app')
@section('title', 'صفحة من '.$account->name)
@section('content')
@php use App\Support\Platform\Counted; @endphp
<div class="lx-head" style="--mh:var(--petrol)">
    <span class="lx-ico" aria-hidden="true">🔎</span><div><h2>صفحة من «{{ $account->name }}»</h2><p>قارنها بما عند المزود الآن. لا تُحفظ، وتختفي حين تغادرها</p></div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('connect.account', $account->id) }}">عُد إلى الحساب</a>
</div>
@if ($why)<p class="wq-say wn">{{ $why }}</p>@endif
<section class="tc-form" aria-labelledby="h-came"><h3 id="h-came">{{ $t['dataset'] }}</h3>
    <div class="tc-spec"><div><h3>جاء في الصفحة</h3><b>{{ Counted::of($t['came'], 'row') }}</b><span>{{ $t['goes_on'] ? 'وبعدها صفحات أخرى' : 'وهي آخر ما عنده' }}</span></div>
        <dl><div><dt>فُهم منها</dt><dd>{{ Counted::of($t['taken'], 'row') }}</dd></div><div><dt>لم يُفهم</dt><dd>{{ $t['refused_all'] ? Counted::of($t['refused_all'], 'row') : 'لا شيء' }}</dd></div><div><dt>لا يقول المزود</dt><dd>{{ $t['untold'] ? implode('، ', $t['untold']) : 'قال كل شيء' }}</dd></div></dl></div>
    @if ($t['refused'] || $t['missing'] || $t['unknown'])
    <ul class="sl-notes">
        @foreach ($t['refused'] as $one)<li>{{ $one['why'] }}@if ($one['field']) ({{ $one['field'] }})@endif @if ($one['key']) <bdi dir="ltr">{{ $one['key'] }}</bdi>@endif</li>@endforeach
        @if ($t['missing'])<li>يعد الموصل بها ولم تأتِ في أي صف: {{ implode('، ', $t['missing']) }}</li>@endif
        @if ($t['unknown'])<li>كلمات لا يعرفها الموصل، فيبقى مكانها مجهولاً: <bdi>{{ implode('، ', $t['unknown']) }}</bdi></li>@endif
    </ul>@endif
</section>

@if (! $t['is_shown'])<p class="wq-say">لا تُعرض عليك الصفوف: هي من مجال لا تقرؤه في شركة المصدر. يراها من يقرؤه ويطلبها بنفسه.</p>
@elseif ($t['rows'])
<section class="tc-form" aria-labelledby="h-rows"><h3 id="h-rows">الصفوف كما فُهمت @if ($t['taken'] > count($t['rows']))<small>أول {{ count($t['rows']) }}</small>@endif</h3>
    @foreach ($t['rows'] as $row)
    <details class="wq-more" @if ($loop->first) open @endif><summary><bdi dir="ltr">{{ $row['key'] }}</bdi>@if ($row['is_gone']) <span class="bdg wn">زال عند المزود</span>@endif</summary>
        <div class="sl-src"><dl>@foreach ($row['fields'] as $field)<div><dt>{{ $field['name'] }}</dt><dd><bdi>{{ $field['value'] }}</bdi></dd></div>@endforeach</dl></div></details>
    @endforeach
</section>
@endif

<section class="ai-form" id="confirm" aria-labelledby="h-confirm"><h3 id="h-confirm">هل هي صحيحة؟</h3>
    @if ($whyNot)<p class="tc-none">{{ $whyNot }}</p>
    @else
    <p class="tc-none">قارن بعض الصفوف بما تراه في لوحة المزود: الأرقام والمبالغ والأيام. تأكيدك يُسجَّل باسمك، وهو ما يرفع درجة إثبات الموصل.</p>
    <form method="POST" action="{{ route('connect.account.confirm', $account->id) }}">@csrf<input type="hidden" name="change" value="{{ $change }}">
        <label class="row"><input type="checkbox" name="is_trial" value="1" @checked($isTrial)> هذا حساب تجريبي، لا حساب عمل حقيقي</label>
        <button class="btn p">أؤكد أنها صحيحة</button></form>
    @endif
</section>
@endsection
