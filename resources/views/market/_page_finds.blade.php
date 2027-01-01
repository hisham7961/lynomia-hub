{{-- ما استُخرج من صفحة: ما أعلنته بياناً ينتظر إنساناً، وسطورُ أسعارها يكتب منها بنفسه، وما قُرئ من صفحاتها. يتوقع $f من PageFinds::of و$p و$theirs و$mayWrite و$post --}}
@php use App\Support\Platform\Counted; use App\Support\Insights\Strategy\Market\PageFinds; use App\Support\Insights\Strategy\Market\RivalDesk; use App\Support\Money\CurrencyCode; use App\Support\Research\Extraction\StatedPrice; $mine = $theirs[$p['rival_id']] ?? []; $mayWrite = $mayWrite && RivalDesk::writesPrices(auth()->user()); @endphp
@if ($f['waiting'])<p class="sub"><b>أسعارٌ أعلنتها الصفحة في بياناتها ولم تُكتب بعد</b>. اقرأ ما أعلنته ثم اقبله أو رُدّه.</p>
<ul class="wq-acted">@foreach ($f['waiting'] as $x)<li id="f-{{ $x['id'] }}"><span>{{ $x['name'] }}: <b><bdi>{{ $x['money'] }}</bdi></b></span>
    <small><q dir="auto" style="overflow-wrap:anywhere">{{ $x['passage'] }}</q> <a href="{{ $x['url'] }}" rel="noopener noreferrer nofollow" target="_blank">الصفحة</a>، قُرئت في <bdi>{{ $x['read_on'] }}</bdi></small>
    @if ($mayWrite && ! $p['rival_id'])<small>ليست الصفحةُ لمنافس: اختر منافسَها أدناه لتقبل أسعارَها.</small>
    @elseif ($mayWrite)<details class="wq-more"><summary>احسم أمرَه</summary>
        <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="accept"><input type="hidden" name="page" value="{{ $p['id'] }}"><input type="hidden" name="fact" value="{{ $x['id'] }}"><input type="hidden" name="seen" value="{{ $x['seen'] }}">
            @if ($mine)<label>لأيِّ صنفٍ من أصنافه<select class="inp" name="item"><option value="">صنفٌ جديد بالاسم المكتوب</option>@foreach ($mine as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></label>@endif
            <label>اسمُ الصنف الجديد<input class="inp" name="name" maxlength="200" value="{{ $x['name'] }}"></label>
            <button class="btn p">اقبل السعر</button></form>
        <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="refuse"><input type="hidden" name="page" value="{{ $p['id'] }}"><input type="hidden" name="fact" value="{{ $x['id'] }}"><input type="hidden" name="seen" value="{{ $x['seen'] }}">
            <label>لماذا تردّه؟<input class="inp" name="why" maxlength="300" required></label><button class="btn">رُدّه</button></form></details>@endif</li>@endforeach</ul>
@elseif ($f['versions'])<p class="wq-nil">لم تعلن الصفحةُ في بياناتها سعراً جديداً يُقبل كما هو.@foreach ($f['why'] as $k => $n) {{ StatedPrice::WHY[$k] }}.@endforeach</p>@else<p class="wq-nil">لم تُقرأ بعدُ لاستخراج أسعارها.</p>@endif
@foreach ($f['versions'] as $v)@continue($v['lines'] === [])@php $back = old('do') === 'write' && hub_str(old('version')) === (string) $v['id']; $was = fn ($k) => $back ? hub_str(old($k)) : ''; @endphp
<details class="wq-more" id="l-{{ $v['id'] }}" @if ($back) open @endif><summary>{{ Counted::of($v['priced'], 'line') }} فيها سعر، في {{ $v['title'] ?: 'الصفحة' }}</summary>
    <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="write"><input type="hidden" name="page" value="{{ $p['id'] }}"><input type="hidden" name="version" value="{{ $v['id'] }}">
        <fieldset class="wide" style="border:0;padding:0;margin:0;min-width:0"><legend>اقرأها واكتب السعر بنفسك. قرأناها في <bdi>{{ $v['read_on'] }}</bdi>.</legend>
        @foreach ($v['lines'] as $at => $l)<label style="display:flex;gap:8px;align-items:flex-start;padding:8px 0;min-height:44px">@if ($mayWrite && $p['rival_id'])<input type="radio" name="line" value="{{ $at }}" required style="margin-top:6px" @checked($was('line') === (string) $at)>@endif<span dir="auto" style="min-width:0;overflow-wrap:anywhere">@foreach ($l['before'] as $b)<small style="display:block">{{ $b }}</small>@endforeach<b style="display:block">{{ $l['line'] }}</b>@foreach ($l['after'] as $b)<small style="display:block">{{ $b }}</small>@endforeach</span></label>@endforeach</fieldset>
        @if ($v['priced'] > count($v['lines']))<p class="wide">هذه أوّلُ {{ Counted::of(count($v['lines']), 'line') }}، والباقي في <a href="{{ route('market.pages.text', ['id' => $p['id'], 'version' => $v['id']]) }}">نصِّ الصفحة</a>.</p>@endif
        @if ($mayWrite && ! $p['rival_id'])<p class="wide">ليست الصفحةُ لمنافس: اختر منافسَها أدناه لتكتب أسعارَها.</p>
        @elseif ($mayWrite)
        @if ($mine)<label>الصنف<select class="inp" name="item"><option value="">صنفٌ جديد بالاسم المكتوب</option>@foreach ($mine as $id => $n)<option value="{{ $id }}" @selected($was('item') === (string) $id)>{{ $n }}</option>@endforeach</select></label>@endif
        <label>اسمُ الصنف الجديد<input class="inp" name="name" maxlength="200" value="{{ $was('name') }}"></label>
        <label>السعر<input class="inp mono" name="amount" inputmode="decimal" required value="{{ $was('amount') }}"></label>
        <label>العملة<select class="inp" name="currency" required><option value="">اختر</option>@foreach (RivalDesk::CURRENCIES as $c)<option value="{{ $c }}" @selected($was('currency') === $c)>{{ CurrencyCode::label($c) }}</option>@endforeach</select></label>
        <label>لأيِّ شيءٍ هذا السعر<select class="inp" name="for" required><option value="">اختر</option>@foreach (PageFinds::FOR as $k => $n)<option value="{{ $k }}" @selected($was('for') === $k)>{{ $n }}</option>@endforeach</select></label>
        <label>الوحدة، إن كان لوحدةٍ منه<input class="inp" name="unit" maxlength="40" value="{{ $was('unit') }}"></label>
        <button class="btn p">اكتب السعر</button>@endif</form></details>@endforeach
@if ($f['versions'])<ul class="wq-acted">@foreach ($f['versions'] as $v)<li><span><a href="{{ route('market.pages.text', ['id' => $p['id'], 'version' => $v['id']]) }}">{{ $v['title'] ?: 'نصُّ الصفحة' }}</a> <small dir="ltr">{{ \Illuminate\Support\Str::limit($v['url'], 80) }}</small></span>
    <small>هذا نصُّها من <bdi>{{ $v['since'] }}</bdi> إلى <bdi>{{ $v['read_on'] }}</bdi>، يومِ آخر قراءة.@if ($v['cut']) أطولُ مما نحفظ، فلم يُقرأ آخرُها.@endif
    @if ($v['before'])@foreach ($v['gone'] as $l) كان: <q>{{ $l }}</q>.@endforeach @foreach ($v['added'] as $l) صار: <q>{{ $l }}</q>.@endforeach @endif</small></li>@endforeach</ul>@endif
