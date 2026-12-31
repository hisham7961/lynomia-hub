{{-- ما استُخرج من صفحة: أسعارٌ بسطرها تنتظر إنساناً، وما قُرئ من صفحاتها. يتوقع $f من PageFinds::of و$p و$theirs و$mayWrite و$post --}}
@php use App\Support\Insights\Strategy\Market\RivalDesk; use App\Support\Money\CurrencyCode; use App\Support\Platform\Counted; $mine = $theirs[$p['rival_id']] ?? []; @endphp
@if ($f['waiting'])<p class="sub"><b>أسعارٌ قرأناها ولم تُكتب بعد</b>. اقرأ سطرَها ثم اقبلها أو رُدّها.</p>
<ul class="wq-acted">@foreach ($f['waiting'] as $x)<li id="f-{{ $x['id'] }}"><span>{{ $x['name'] }}: <b><bdi>{{ $x['money'] }}</bdi></b></span>
    <small><q>{{ $x['passage'] }}</q> <a href="{{ $x['url'] }}" rel="noopener noreferrer nofollow" target="_blank">الصفحة</a>، قُرئت في <bdi>{{ $x['read_on'] }}</bdi></small>
    @if ($mayWrite && ! $p['rival_id'])<small>ليست الصفحةُ لمنافس: اختر منافسَها أدناه لتقبل أسعارَها.</small>
    @elseif ($mayWrite)<details class="wq-more"><summary>احسم أمرَه</summary>
        <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="accept"><input type="hidden" name="page" value="{{ $p['id'] }}"><input type="hidden" name="fact" value="{{ $x['id'] }}"><input type="hidden" name="seen" value="{{ $x['seen'] }}">
            @if ($mine)<label>لأيِّ صنفٍ من أصنافه<select class="inp" name="item"><option value="">صنفٌ جديد بالاسم المكتوب</option>@foreach ($mine as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></label>@endif
            <label>اسمُ الصنف الجديد<input class="inp" name="name" maxlength="200" value="{{ $x['name'] }}"></label>
            @if ($x['currency'] === null)<label>العملة<select class="inp" name="currency" required><option value="">اختر</option>@foreach (RivalDesk::CURRENCIES as $c)<option value="{{ $c }}">{{ CurrencyCode::label($c) }}</option>@endforeach</select></label>@endif
            <button class="btn p">اقبل السعر</button></form>
        <form method="POST" action="{{ $post }}" class="sl-task">@csrf<input type="hidden" name="do" value="refuse"><input type="hidden" name="page" value="{{ $p['id'] }}"><input type="hidden" name="fact" value="{{ $x['id'] }}"><input type="hidden" name="seen" value="{{ $x['seen'] }}">
            <label>لماذا تردّه؟<input class="inp" name="why" maxlength="300" required></label><button class="btn">رُدّه</button></form></details>@endif</li>@endforeach</ul>
@elseif ($f['versions'])<p class="wq-nil">لا سعرَ جديداً في ما قرأناه.</p>@else<p class="wq-nil">لم تُقرأ بعدُ لاستخراج أسعارها.</p>@endif
@if ($f['unsure'])<p class="wq-nil">وفيها {{ Counted::of($f['unsure'], 'line') }} بسعرٍ لم نعرف لأيِّ شيءٍ هو أو كم هو. اقرأها بنفسك.</p>@endif
@if ($f['versions'])<ul class="wq-acted">@foreach ($f['versions'] as $v)<li><span><a href="{{ route('market.pages.text', ['id' => $p['id'], 'version' => $v['id']]) }}">{{ $v['title'] ?: 'نصُّ الصفحة' }}</a> <small dir="ltr">{{ \Illuminate\Support\Str::limit($v['url'], 80) }}</small></span>
    <small>كما هي منذ <bdi>{{ $v['since'] }}</bdi>، وقُرئت في <bdi>{{ $v['read_on'] }}</bdi>.@if ($v['cut']) أطولُ مما نحفظ، فلم يُقرأ آخرُها.@endif
    @if ($v['before'])@foreach ($v['gone'] as $l) كان: <q>{{ $l }}</q>.@endforeach @foreach ($v['added'] as $l) صار: <q>{{ $l }}</q>.@endforeach @endif</small></li>@endforeach</ul>@endif
