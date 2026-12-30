@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'المركز القانوني')
@section('content')
@php
    $u = auth()->user(); $edit = hub_can($u, 'contracts', 'e');
    // العقدُ المنتهي والالتزامُ المستحقُّ على أفقٍ واحد: ما فات، ثم الأسبوعان، ثم الشهر، ثم ما بعده
    $pins = collect($expiring)->map(fn ($c) => ['d' => (int) $c->days, 'at' => $c->end, 'k' => 'عقد', 'title' => FieldMask::title('contracts', $c), 'url' => route('m.show', ['contracts', $c->id]),
            'sub' => implode('، ', array_filter([$c->type, $c->party, $c->value ? number_format((float) $c->value, 0) . ' ' . FieldMask::text('contracts', 'currency', $c->currency) : null, $c->renewal ? 'التجديد: ' . $c->renewal : null])),
            'edit' => $edit ? route('m.edit', ['contracts', $c->id]) : null])
        ->concat(collect($obligations)->filter(fn ($o) => $o->due)->map(fn ($o) => ['d' => (int) now()->startOfDay()->diffInDays($o->due->copy()->startOfDay(), false), 'at' => $o->due, 'k' => 'التزام', 'title' => FieldMask::title('obligations', $o), 'url' => route('m.show', ['obligations', $o->id]),
            'sub' => implode('، ', array_filter([$o->status ?: 'قائم', $obUsers[$o->owner_id] ?? null, $o->amount ? number_format($o->amount, 0) . ' ' . FieldMask::text('obligations', 'currency', $o->currency) : null])), 'edit' => null]))
        ->sortBy('d');
    $bands = [['فات موعدُه', 'late', fn ($d) => $d < 0], ['خلال أسبوعين', 'soon', fn ($d) => $d >= 0 && $d <= 14], ['خلال شهر', '', fn ($d) => $d > 14 && $d <= 31], ['خلال شهرين', '', fn ($d) => $d > 31]];
    $most = fn ($rows) => max(1, collect($rows)->max('value'));
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('contracts')['color'] }}">
    <span class="lx-ico">⚖️</span>
    <div><h2>المركز القانوني</h2><p>@if ($see['active'])<b>{{ $kpi['active'] }}</b> مستنداً سارياً @else عدد الساري {{ FieldMask::TEXT }} @endif، قيمتها @if ($see['value'])<b>{{ number_format($kpi['value'], 0) }}</b> {{ $currency }} @else {{ FieldMask::TEXT }} @endif</p></div>
    <div class="spacer"></div>
    @if (hub_can($u, 'contracts', 'a'))<a class="btn p sm" href="{{ route('m.create', 'contracts') }}">＋ مستند قانوني</a>@endif
</div>
@include('partials.lens', ['lensModules' => ['contracts', 'obligations', 'rules']])
@if ($converted ?? false)
    @include('partials._convertedcur', ['currency' => $currency, 'what' => 'بطاقةُ «قيمة الساري»'])
@elseif ($mixed ?? false)
    @include('partials._mixedcur', ['currency' => $currency, 'what' => 'بطاقةُ «قيمة الساري»',
                                    'missing' => $curMissing ?? []])
@endif


<section class="wq-hz" aria-label="أفق المواعيد">
    <header class="wq-h"><h3>ما يحلّ موعده</h3><p>@if (! $see['end'])<b>نهايات العقود {{ FieldMask::TEXT }}</b>@endif @if (! $see['due'])<b>مواعيد الالتزامات محجوبة عن دورك</b>@endif @if ($see['end'] && $kpi['overdue'])<b class="late">{{ $kpi['overdue'] }} تجاوزت النهاية بلا تجديد</b>@endif @if ($see['end'])<b class="{{ $kpi['soon'] ? 'soon' : '' }}">{{ $kpi['soon'] }} تنتهي خلال ٦٠ يوماً</b>@endif</p></header>
    <div class="wq-bands">
    @foreach ($bands as [$bn, $bc, $in])
        @php $here = $pins->filter(fn ($p) => $in($p['d'])); @endphp
        <div class="wq-band {{ $bc }} {{ $here->isEmpty() ? 'nil' : '' }}"><h4>{{ $bn }} <small>{{ $here->count() }}</small></h4>
            <ul>@forelse ($here as $p)
                <li><b class="wq-day">{{ abs($p['d']) }}<small>{{ $p['d'] < 0 ? 'يوم مضى' : 'يوم' }}</small></b>
                    <div><a href="{{ $p['url'] }}">{{ \Illuminate\Support\Str::limit($p['title'], 44) }}</a><small>{{ $p['k'] }} {{ substr((string) $p['at'], 0, 10) }}@if ($p['sub'])، {{ $p['sub'] }}@endif</small>
                    @if ($p['edit'])<a class="btn ghost xs" href="{{ $p['edit'] }}">جدّد أو عدّل</a>@endif</div></li>
            @empty<li class="z">لا شيء</li>@endforelse</ul></div>
    @endforeach
    </div>
    <p class="wq-nil">@if ($expiringN)<b>يستحق التجديد {{ $expiringN }}</b>{{ $expiringN > 12 ? '، معروضٌ منها الأقربُ انتهاءً' : '' }}. @endif @if ($obligationsN > 10)المعروض من الالتزامات الأقربُ استحقاقاً من {{ $obligationsN }}. @endif @if ($pins->isEmpty() && $see['end'] && $see['due'])لا مستندات تقترب من النهاية ولا التزامات خلال ٣١ يوماً. @endif<a href="{{ route('m.index', 'obligations') }}">كل الالتزامات</a></p>
</section>

<section class="wq-trays" aria-label="ما توقّف في طريقه">
    <div class="wq-tray h-coral"><h3>عالقة بلا توقيع أكثر من ٧ أيام <b>{{ $stuckN }}</b></h3>
        <ul>@forelse ($stuck as $q)
            <li><a href="{{ route('esign.doc', $q->id) }}">{{ \Illuminate\Support\Str::limit($q->title, 44) }}</a><small>أُرسل {{ $q->sent_at->diffForHumans() }}، فُتح {{ $q->opens }}×</small>
                @if ($edit)<form method="POST" action="{{ route('esign.resend', $q->id) }}">@csrf<button class="btn ghost xs">أرسل تذكيراً</button></form>@endif</li>
        @empty<li class="z">لا وثائق عالقة، كل المرسَل يتحرك</li>@endforelse</ul>@if ($stuckN > 8)<p class="wq-nil">المعروض الأقدمُ إرسالاً</p>@endif</div>
    <div class="wq-tray h-violet"><h3>موافقات معلقة <b>{{ $pendingStepsN }}</b></h3>
        <ul>@forelse ($pendingSteps as $st)
            <li><a href="{{ route('esign.doc', $st->req->id) }}">{{ \Illuminate\Support\Str::limit($st->req->title, 40) }}</a><small>مرحلة {{ $st->stage }}: {{ $st->label ?: $st->kind }}</small></li>
        @empty<li class="z">لا موافقات معلقة</li>@endforelse</ul>@if ($pendingStepsN > 8)<p class="wq-nil">المعروض الأقدم</p>@endif</div>
    <div class="wq-tray h-teal"><h3>خط التجديد @if ($see['renewals'])<b>{{ $renewalsN }}</b>@endif</h3>
        <ul>@forelse ($renewals as $r)
            <li><a href="{{ route('m.show', ['contracts', $r->id]) }}">{{ \Illuminate\Support\Str::limit(FieldMask::title('contracts', $r), 40) }}</a><small><span class="mono ltr">{{ $r->doc_no }}</span> {{ $r->status === 'مسودة' ? 'مسودة تجديد' : $r->status }}</small></li>
        @empty<li class="z">{{ $see['renewals'] ? 'لا تجديدات جارية' : 'حالات العقود محجوبة عن دورك' }}</li>@endforelse</ul>@if ($renewalsN > 8)<p class="wq-nil">المعروض الأحدث</p>@endif</div>
</section>

<section class="wq-ledger">
    <div><h3>قيمة الساري بالعملة</h3>
        <dl>@forelse ($values as $v)<div><dt>{{ $v->currency ?: 'بلا عملة' }} <small>{{ $v->c }} عقد</small></dt><dd class="mono">{{ number_format((float) $v->s, 0) }}</dd></div>
        @empty<p class="wq-nil">{{ $see['value'] ? 'لا عقود سارية بقيم — لا توجد بيانات مقارنة' : 'القيمة ' . FieldMask::TEXT }}</p>@endforelse</dl></div>
    @foreach (array_filter(['الأنواع' => $see['types'] ? $types : null, 'الساري بالمسؤول' => $see['owners'] ? $byOwner : null], fn ($x) => $x !== null) as $h => $rows)
        <div><h3>{{ $h }}</h3><ul class="wq-bars">@forelse ($rows as $x)<li><span>{{ $x['label'] }}</span><i style="--w:{{ round($x['value'] / $most($rows) * 100) }}%"></i><b>{{ $x['value'] }}</b></li>@empty<li class="z">{{ $h === 'الأنواع' ? 'لا بيانات بعد' : 'لا مسؤولون معينون على العقود السارية' }}</li>@endforelse</ul></div>
    @endforeach
</section>

{{-- قاعدتا التنبيه المبذورتان — تفعيلٌ بنقرتك أنت، لا آلياً --}}
@if ($dormantRules->isNotEmpty() && $edit)
    <section class="wq-bell"><h3>قواعد تنبيه جاهزة معطلة</h3><p>فعّلها لتصلك تنبيهات انتهاء العقود كل صباح.</p>
        @foreach ($dormantRules as $r)<form method="POST" action="{{ route('legal.rule.enable', $r->id) }}">@csrf<button class="btn ghost sm">تفعيل: {{ $r->name }}</button></form>@endforeach</section>
@endif
@endsection
