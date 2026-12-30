@extends('layouts.app')
@section('title', 'عملاؤنا ومن نخسره')
@section('content')
@php
    $m = fn (?string $v) => $v === null ? '—' : \App\Support\Money\Money::group($v);
    $list = fn (string $l) => route('companycustomers.records', ['company' => $company, 'list' => $l]);
@endphp
<div class="lx-head" style="--mh:var(--azure)">
    <span class="lx-ico" aria-hidden="true">👥</span><div><h2>عملاؤنا ومن نخسره</h2><p>من أوامر البيع المؤكّدة في أودو. الفروعُ محسوبةٌ لعميلها التجاريّ</p></div>
    @if ($company !== '')<div class="spacer"></div><a class="btn ghost sm" href="{{ route('companysales.index', array_filter(['company' => $company, 'by' => $s['names'] ? 'customer' : null])) }}">مبيعات الشركة</a>@endif
</div>
@if (! $companies)
    @include('partials.empty', ['art' => 'locked', 'text' => hub_is_owner() ? 'لا شركةَ مفعَّلةٌ لأرقام المبيعات بعد. يلزم ربطُ شركةٍ من حساب أودو بشركتها هنا، ثم تفعيلُ القدرة لها.' : 'لم تُفعَّل أرقامُ المبيعات لأيٍّ من شركاتك بعد. التفعيلُ للمالك.'])
@else
@if (count($companies) > 1)
<form method="GET" action="{{ route('companycustomers.index') }}" class="sl-ask" aria-label="اختيار الشركة">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $n)<option value="{{ $id }}" @selected($id === $company)>{{ $n }}</option>@endforeach</select></label><button class="btn">عرض</button></form>
@endif
@if ($s['notes'])<ul class="sl-note sl-notes">@foreach ($s['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>@endif
@unless ($s['names'])<p class="sl-note">أسماءُ العملاء محجوبةٌ عن حسابك، فتظهر هنا الأعدادُ والمجاميعُ وحدَها.</p>@endunless

{{-- ١: من نخسره --}}
@php $l = $s['lapsed']; @endphp
<section class="sl-why" id="lapsed" aria-labelledby="ck-h1"><h3 id="ck-h1">@if ($l['state'] !== 'ok') من توقّف عن الشراء: غيرُ معلوم @elseif ($l['count'] === 0) لم يتوقّف أحدٌ ممّن يشترون بانتظام @else {{ $l['count'] }} توقّفوا عن الشراء بعد انتظام@if ($l['important'])، منهم {{ $l['important'] }} من الأكبر شراءً@endif @endif</h3>
@if ($l['state'] !== 'ok')<p class="sl-note bad">{{ $l['reason'] }}.</p>
@else
    <p class="sub">يُقاس كلُّ عميلٍ بإيقاعه هو: مضى على آخر أمرٍ ثلاثةُ أضعاف فجوته المعتادة، وأسبوعان على الأقلّ، وأكثرُ من أطول انقطاعٍ سابقٍ له. من {{ $l['regular'] }} يشترون بانتظام في آخر سنتين. و{{ $l['irregular'] }} اشتروا في أقلَّ من {{ \App\Support\Metrics\Commerce\CustomerBook::RHYTHM_MIN }} أيّام، فلا إيقاعَ لهم يُحكم به.@if ($l['subscribed']) و{{ $l['subscribed'] }} طال صمتُهم ولهم اشتراكٌ جارٍ في أودو، فلم يُعدّوا.@endif</p>
    @if ($l['rows'])
    <ol class="sl-bars one">@foreach ($l['rows'] as $r)
        <li class="dn"><div class="who"><b><a href="{{ route('companysales.evidence', ['company' => $company, 'metric' => 'sales.confirmed', 'from' => $l['window']['from'], 'to' => $l['window']['to'], 'by' => 'customer', 'group' => $r['key']]) }}">{{ $r['name'] }}</a></b>
                <small>@if ($r['important'])<em>من الأكبر شراءً</em>، @endif اشترى <bdi dir="ltr">{{ $m($r['amount']) }}</bdi> {{ $cur = \App\Support\Money\CurrencyCode::label($l['currency']) }} في سنتين</small></div>
            <div class="track" aria-hidden="true"><i style="--w:{{ min(100, (int) round(100 * $r['silent'] / max(1, max(array_column($l['rows'], 'silent'))))) }}%"></i><s style="--w:{{ min(100, (int) round(100 * (int) $r['every'] / max(1, max(array_column($l['rows'], 'silent'))))) }}%"></s></div>
            <div class="val">{{ \App\Support\Platform\Counted::of($r['silent'], 'day') }} <small>وكان كلَّ {{ $r['every'] }}</small></div></li>@endforeach</ol>
    <p class="sub">الشريطُ أيّامُ الصمت، والعلامةُ عليه فجوتُه المعتادة. توقّفُ الشراء لا يعني أن العميل رحل: قد يكون أمرُه لم يُؤكَّد بعد، أو اشترى عبر شركةٍ أخرى.@if ($l['count'] > count($l['rows'])) <a href="{{ $list('lapsed') }}">كلُّ من توقّف ({{ $l['count'] }})</a>@endif</p>
    @endif
@endif
</section>

@if ($next)@include('companysales._followup', ['action' => route('companycustomers.followup'), 'reject' => route('companycustomers.followup.reject'), 'fresh' => 'تابِع من توقّف بمهمّة', 'why' => 'اقترحها راصدُ العملاء من الحالات المفتوحة. لا تُنشأ حتى تعتمدها.'])@endif

{{-- ٢: من عملاؤنا --}}
@php $g = $s['segments']; @endphp
<section class="sl-why" aria-labelledby="ck-h2"><h3 id="ck-h2">@if ($g['state'] !== 'ok') شرائحُ العملاء: غيرُ متاحة @else اشترى في السنة {{ \App\Support\Platform\Counted::of($g['customers'], 'customer') }} @endif</h3>
@if ($g['state'] !== 'ok')<p class="sl-note bad">{{ $g['reason'] }}.</p>
@elseif ($g['customers'] === 0)
    @include('partials.empty', ['text' => 'لا أوامرَ بيعٍ مؤكّدةٌ باسم عميلٍ في السنة الماضية. هذا صفرٌ مقروءٌ من المصدر.'])
@else
    @php $cur = \App\Support\Money\CurrencyCode::label($g['currency']); $none = array_filter($g['segments'], fn ($x) => $x['customers'] === 0); @endphp
    <p class="sub">كلُّ عميلٍ في شريحةٍ واحدة بثلاثة: متى آخرُ أمر، وكم أمراً، وبكم. من {{ $g['window']['from'] }} إلى {{ $g['window']['to'] }}، والمجموعُ <bdi dir="ltr">{{ $m($g['total']) }}</bdi> {{ $cur }} قبل الضريبة.@if ($g['unnamed']) منه <bdi dir="ltr">{{ $m($g['unnamed']['amount']) }}</bdi> بلا عميلٍ مسجَّل.@endif</p>
    <ol class="sl-bars one">@foreach ($g['segments'] as $x)@continue ($x['customers'] === 0)
        <li class="up"><div class="who"><b>{{ $x['label'] }}</b><small>{{ $x['says'] }}.<br>{{ $x['condition'] }}</small></div>
            <div class="track" aria-hidden="true"><i style="--w:{{ max(0, min(100, (float) $x['share'])) }}%"></i></div>
            <div class="val">@if ($s['names'])<a href="{{ $list($x['key']) }}">{{ \App\Support\Platform\Counted::of($x['customers'], 'customer') }}</a>@else{{ \App\Support\Platform\Counted::of($x['customers'], 'customer') }}@endif <small><bdi dir="ltr">{{ $m($x['amount']) }}</bdi> {{ $cur }}، {{ $x['share'] }}%</small></div></li>@endforeach</ol>
    <p class="sub">الشريطُ حصّةُ الشريحة من المبيعات.@if ($none) بلا عملاءَ الآن: {{ implode('، ', array_column($none, 'label')) }}.@endif الحدودُ من <strong>الإعدادات</strong>.</p>
@endif
</section>

{{-- ٣: الاشتراكات --}}
@php $b = $s['subscriptions']; @endphp
<section class="sl-change" aria-labelledby="ck-h3"><h3 id="ck-h3">{{ $b['name'] }}</h3>
@if ($b['state'] !== 'ok')<p class="sl-note">{{ $b['reason'] }}.</p>
@else
    <p class="sl-fig">@if ($b['monthly'] !== null)<bdi dir="ltr">{{ $m($b['monthly']) }}</bdi> <small>{{ \App\Support\Money\CurrencyCode::label($b['currency']) }}</small>@else<span class="nil">غيرُ متاح: {{ $b['monthly_reason'] }}</span>@endif</p>
    <p class="sub">ما يحسبه أودو شهرياً على الاشتراكات الجارية. ليس «الإيراد المتكرر» في Hub ولا يُجمع معه، وليس مبلغَ فاتورةٍ قادمة.@if ($b['unpriced']) و{{ $b['unpriced'] }} جاريةٌ بلا مبلغٍ في المصدر، خارجَ المجموع.@endif</p>
    <dl class="sl-counts">@foreach (\App\Support\Metrics\Commerce\Subscriptions::LISTS as $k => $n)
        <div><dt>{{ $n }}@if (in_array($k, ['started', 'ended'], true)) <small>من <bdi>{{ $b['period']['from'] }}</bdi> إلى <bdi>{{ $b['period']['to'] }}</bdi></small>@elseif ($k === 'renewing') <small>حتى <bdi>{{ $b['soon_until'] }}</bdi></small>@endif</dt><dd>@if ($b['counts'][$k])<a href="{{ $list('subs_' . $k) }}">{{ $b['counts'][$k] }}</a>@else 0 @endif</dd></div>@endforeach</dl>
    @if ($b['closed_undated'])<p class="sub">و{{ $b['closed_undated'] }} أُغلقت بلا يومِ نهايةٍ في المصدر، فلا تدخل في «انتهت».</p>@endif
@endif
</section>

<section class="sl-src" aria-labelledby="ck-h4"><h3 id="ck-h4">من أين هذه الأرقام</h3>
    <dl><div><dt>المصدر</dt><dd>أوامرُ البيع المؤكّدة كما استُوردت من أودو للقراءة، بلا ضريبة. لا يدخل فيها مستندٌ مسجَّلٌ في Hub. {{ \App\Support\Metrics\Commerce\Coverage::RETURNS }}</dd></div>
        <div><dt>آخرُ يومٍ مكتمل</dt><dd>{{ $s['as_of'] ?? 'لم يكتمل بعد' }}</dd></div></dl></section>
@endif
@endsection
