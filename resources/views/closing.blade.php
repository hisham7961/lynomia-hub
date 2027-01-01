@extends('layouts.app')
@section('title', 'إقفال الفترات')
@section('content')
@php $on = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('Y-m-d H:i') : ''; $act = route('closing.act'); $max = \App\Support\Finance\Closing\Closings::TEXT_MAX; @endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('entries')['color'] }}"><span class="lx-ico">🔒</span><div><h2>إقفال الفترات</h2></div><div class="spacer"></div><a class="btn ghost sm" href="{{ route('m.index', 'entries') }}">القيود</a></div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لم يُفعَّل إقفالُ الفترات لشركةٍ بعد. فعّل «إقفال الفترات المالية» للشركة من لوح القدرات.' : 'لم يُفعَّل إقفالُ الفترات لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@if (count($companies) > 1)<form method="GET" action="{{ route('closing.index') }}" class="sl-ask" aria-label="اختيار الشركة"><label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label><button class="btn">عرض</button></form>@endif
<p class="sl-sum">@if ($s['through'])<span>دفاترُ {{ $companies[$company] }} مقفلةٌ حتى</span> <b><bdi dir="ltr">{{ $s['through'] }}</bdi></b>@else<span class="nil">لا فترةَ مقفلةً في دفاتر {{ $companies[$company] }}.</span>@endif</p>
@if ($s['setting'] && $s['setting'] !== $s['own'] && $s['setting'] === $s['through'])<p class="sl-note">هذا التاريخُ من إعداد «الدفاتر مقفلة حتى تاريخ» لكلِّ الشركات، ويمنع القيودَ وحدها. إقفالُ الشركة بتوقيعين يمنع القيودَ والمستندات.</p>@endif

@if ($changed['all'])
<section class="rc-group" aria-labelledby="cl-c"><h3 id="cl-c">تغيّر بعد الإقفال ما طوبقت به الفترة</h3>
    <p class="sl-note">استُرجعت ملفاتٌ من مصادرها وفيها حركاتٌ طوبقت في أيّامٍ مقفلة. القيودُ والمستنداتُ لم تتغيّر. راجع المطابقة. ويبقى هذا هنا حتى تُقفل الفترةُ من جديد.</p>
    <ul class="sl-with">@foreach ($changed['all'] as $one)<li>@if ($one['id'])<a href="{{ route('sources.files.show', $one['id']) }}"><bdi>{{ $one['name'] }}</bdi></a>@elseملفٌّ من مصدرٍ لا تراه@endif، استُرجع <bdi dir="ltr">{{ $one['at']->setTimezone(config('app.timezone'))->format('Y-m-d H:i') }}</bdi>. الحركاتُ المطابَقة: {{ number_format($one['matched']) }}، @if ($one['first'] === $one['last'])يوم <bdi dir="ltr">{{ $one['first'] }}</bdi>@elseمن <bdi dir="ltr">{{ $one['first'] }}</bdi> إلى <bdi dir="ltr">{{ $one['last'] }}</bdi>@endif.</li>@endforeach</ul>
    @if ($changed['more'])<p class="sub">وغيرُها: {{ \App\Support\Platform\Counted::of($changed['more'], 'file') }}. المعروضُ أحدثُ ما أُحضر.</p>@endif
</section>
@endif

@if ($w = $s['waiting'])
<section class="sl-next" aria-labelledby="cl-h"><h3 id="cl-h">طلبُ إقفالٍ حتى <bdi dir="ltr">{{ $w['through'] }}</bdi></h3>
    <p>طلبه {{ $w['asked_by'] }}، <bdi dir="ltr">{{ $on($w['asked_at']) }}</bdi>.@if ($w['note']) «{{ $w['note'] }}»@endif يُقفل به من القيود {{ $w['covers']['entries'] }}، ومن المستندات {{ $w['covers']['documents'] }}.</p>
    @if ($w['blockers']['entries'] || $w['blockers']['documents'])<p class="sl-note bad">في الفترة مسوداتٌ تمنع الإقفال: قيودٌ {{ $w['blockers']['entries'] }}، ومستنداتٌ {{ $w['blockers']['documents'] }}.</p>@endif
    @if ($s['why'])<p class="sl-note">{{ $s['why'] }}.</p>@endif
    @if ($s['can']['approve'])<form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="id" value="{{ $w['id'] }}"><button class="btn p" name="do" value="approve">أقفل الفترة</button></form>@endif
    @if ($s['can']['refuse'])<details class="sl-no"><summary class="btn ghost">ارفض</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="id" value="{{ $w['id'] }}">
        <label class="wide">السبب <textarea class="inp" name="text" rows="2" maxlength="{{ $max }}" required>{{ old('text') }}</textarea></label><button class="btn" name="do" value="refuse">ارفض الطلب</button></form></details>@endif
    @if ($s['can']['withdraw'])<form method="POST" action="{{ $act }}" class="sl-no">@csrf<input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="id" value="{{ $w['id'] }}"><button class="btn ghost" name="do" value="withdraw">اسحب الطلب</button></form>@endif
</section>
@elseif ($s['can']['ask'])
<section class="sl-next" aria-labelledby="cl-a"><h3 id="cl-a">اطلب إقفالاً</h3>
    <p class="sub">بعد الإقفال لا يُنشأ قيدٌ ولا مستندٌ بتاريخٍ في الفترة ولا يُعدَّل ولا يُحذف. يعتمده شخصٌ ثانٍ.</p>
    <form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="company" value="{{ $company }}">
        <label>آخرُ يومٍ في الفترة <input class="inp" type="date" name="through" required max="{{ now()->subDay()->toDateString() }}" value="{{ old('through', $s['suggest']) }}"></label>
        <label class="wide">ملاحظة، إن شئت <textarea class="inp" name="text" rows="2" maxlength="{{ $max }}">{{ old('text') }}</textarea></label>
        <button class="btn p" name="do" value="ask">أرسل للاعتماد</button></form></section>
@endif

@if ($s['can']['reopen'])
@php $last = collect($s['history'])->where('state', 'closed')->sortByDesc('through')->first(); @endphp
@if ($last)<details class="sl-no"><summary class="btn ghost">أعد فتح ما أُقفل حتى {{ $last['through'] }}</summary><form method="POST" action="{{ $act }}" class="sl-task">@csrf<input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="id" value="{{ $last['id'] }}">
    <label class="wide">لماذا؟ <textarea class="inp" name="text" rows="2" maxlength="{{ $max }}" required>{{ old('text') }}</textarea></label><button class="btn" name="do" value="reopen">أعد الفتح</button></form></details>@endif
@endif

@if ($s['history'])
<div class="tblwrap sl-docs"><table class="tbl"><caption class="vh">ما أُقفل وما أُعيد فتحُه</caption><thead><tr><th scope="col">حتى</th><th scope="col">الحال</th><th scope="col">من وقّع</th></tr></thead>
    <tbody>@foreach ($s['history'] as $h)<tr><th scope="row"><bdi dir="ltr">{{ $h['through'] }}</bdi></th><td><span class="bdg {{ $h['state'] === 'closed' ? 'ok' : 'g' }}">{{ $h['label'] }}</span></td>
        <td>طلبه {{ $h['asked_by'] }}@if ($h['decided_by'] && $h['state'] !== 'withdrawn')، و{{ $h['state'] === 'refused' ? 'رفضه' : 'اعتمده' }} {{ $h['decided_by'] }}@endif <small class="sub"><bdi dir="ltr">{{ $on($h['decided_at'] ?? $h['asked_at']) }}</bdi></small>
            @if ($h['version'] && \App\Support\Sources\MirrorScope::deniedArea('books', auth()->user()) === null)<small class="sub"><a href="{{ route('closing.balances', $h['id']) }}">الأرصدةُ التي أُقفلت عليها@if ($h['version'] > 1)، النسخة {{ $h['version'] }}@endif</a>@if ($h['balanced'] === false) <span class="bdg bad">الدفاترُ لم تتوازن يومَها</span>@endif</small>@endif
            @if ($h['decision_reason'])<small class="sub">«{{ $h['decision_reason'] }}»</small>@endif
            @if ($h['reopened_by'])<small class="sub">أعاد فتحَها {{ $h['reopened_by'] }}، {{ $on($h['reopened_at']) }}: «{{ $h['reopen_reason'] }}»</small>@endif</td></tr>@endforeach</tbody></table></div>
@endif
<ul class="sl-notes"><li>دفعةٌ اليومَ على فاتورةٍ من فترةٍ مقفلة ممكنة، وقيدُها في يومٍ مفتوح.</li><li>لا يُقفل ما فيه مسودات.</li><li>هذا عن قيود Hub ومستنداته. دفاترُ أودو تُقفل في أودو.</li></ul>
@endif
@endsection
