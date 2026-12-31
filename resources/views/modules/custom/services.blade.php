@use('App\Support\Platform\Modules\FieldMask')
@php
    use App\Support\Finance\Currency;
    $svcCanCost = hub_field_mode(auth()->user(), 'services', 'cost') !== 'hide';
    $svcSee = fn ($k) => hub_field_mode(auth()->user(), 'services', $k) !== 'hide';
    $svcPrice = $svcSee('price') ? (float) ($row->price ?? 0) : 0.0;
    $svcCost = (float) ($row->cost ?? 0);
    $svcMargin = ($svcCanCost && $svcPrice > 0) ? round(($svcPrice - $svcCost) * 100 / $svcPrice, 1) : null;
    $svcNum = fn ($v) => $v === null ? '—' : number_format((float) $v, ((float) $v == (int) $v) ? 0 : 2);
    $svcCur = $row->currency ?: '';

    // من ينافس هذه الخدمة: المرتبطون بها صراحةً + من أُسندت إليه في سجلهم
    $svcRivals = collect(); $svcHid = fn (string|array $k) => FieldMask::hidden('competitors', $k);
    if (hub_can(auth()->user(), 'competitors', 'v')) {
        $ids = array_values(array_filter((array) ($row->competitor_ids ?? [])));
        $svcRivals = FieldMask::rows('competitors', hub_scope(\App\Models\Competitor::query(), 'competitors')->whereNull('deleted_at')
            ->where(fn ($q) => $q->when(! $svcHid('serviceId'), fn ($w) => $w->where('service_id', $row->id))->orWhereIn('id', $ids))
            ->when(! $svcHid('threat'), fn ($q) => $q->orderByRaw("CASE threat WHEN 'مرتفع' THEN 1 WHEN 'متوسط' THEN 2 ELSE 3 END"))
            ->orderBy('name')->orderBy('id')->limit(20)->get());
    }
    // والمدى بعملةِ الخدمة: ما لا سعرَ صرفٍ لعملته لا يدخله، ويبقى في سطره بعملته
    $svcIn = fn (string $col) => $svcHid('currency') || ! $svcSee('currency') ? collect()
        : $svcRivals->filter(fn ($c) => (float) $c->{$col} > 0)->map(fn ($c) => Currency::convert((float) $c->{$col}, $c->currency, $row->currency))->filter(fn ($v) => $v !== null)->values();
    $svcLows = $svcIn('price_from');
    $svcHighs = $svcIn('price_to');

    // أفكار تطوّر هذه الخدمة: المرتبطة بها صراحةً أو المسندة إليها
    $svcIdeas = collect();
    if (hub_can(auth()->user(), 'ideas', 'v')) {
        $iids = array_values(array_filter((array) ($row->idea_ids ?? [])));
        $svcIdeas = FieldMask::rows('ideas', hub_scope(\App\Models\Idea::query(), 'ideas')->whereNull('deleted_at')
            ->where(fn ($q) => $q->when(! FieldMask::hidden('ideas', 'serviceId'), fn ($w) => $w->where('service_id', $row->id))->orWhereIn('id', $iids))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(12)->get());
    }
@endphp

@if ($svcRivals->isNotEmpty() || $svcMargin !== null)
<section class="wq-mkt"><h3>موقعنا من السوق</h3>
    <div class="wq-us"><b class="mono">{{ $svcSee('price') ? $svcNum($svcPrice ?: null) : FieldMask::TEXT }}</b><span>سعرنا {{ $svcCur }}{{ $row->cycle ? '، ' . $row->cycle : '' }}{{ $row->unit ? '، ' . $row->unit : '' }}</span>
        @if ($svcMargin !== null)<span class="{{ $svcMargin < 20 ? 'late' : '' }}">هامش {{ $svcMargin }}٪ فوق تكلفة {{ $svcNum($svcCost) }}</span>@endif
        @if ($row->min_price && $svcSee('minPrice'))<span>أدنى سعر يُقبل {{ $svcNum($row->min_price) }}</span>@endif</div>
    @if ($svcLows->count())
        @php
            $lo = $svcLows->min(); $hi = $svcHighs->count() ? $svcHighs->max() : $svcLows->max();
            $mn = $svcPrice > 0 ? min($lo, $svcPrice) : $lo; $mx = $svcPrice > 0 ? max($hi, $svcPrice) : $hi;
            $span = max(0.0001, $mx - $mn); $at = fn ($v) => round(($v - $mn) * 100 / $span, 1);
            $pos = $svcPrice > 0 ? (int) round($at($svcPrice)) : null;
        @endphp
        <div class="wq-ruler"><div class="wq-rule-l" aria-hidden="true"><i style="--a:{{ $at($lo) }}%;--z:{{ max(2, $at($hi) - $at($lo)) }}%"></i>@if ($pos !== null)<b style="--a:{{ $pos }}%"></b>@endif</div>
            <small>أرخص منافس معلن {{ $svcNum($lo) }}، وأغلاهم {{ $svcNum($hi) }}@if ($pos !== null)، وسعرنا {{ $pos <= 33 ? 'في الثلث الأرخص' : ($pos >= 67 ? 'في الثلث الأغلى' : 'في الوسط') }}@endif</small></div>
        @if ($pos !== null && $pos >= 67 && ! $row->value_prop)<p class="wq-say wn">سعرنا في الثلث الأغلى و«عرض القيمة» فارغ — السعر الأعلى يحتاج سبباً مكتوباً يُقال للعميل.</p>@endif
    @endif
    @if ($svcRivals->isNotEmpty())
        <ul class="wq-foes">@foreach ($svcRivals as $c)
            <li class="{{ $c->threat === 'مرتفع' ? 'late' : ($c->threat === 'متوسط' ? 'soon' : '') }}"><a href="{{ route('m.show', ['competitors', $c->id]) }}">{{ $c->name }}</a><small>تهديد {{ $c->threat ?: FieldMask::text('competitors', 'threat', 'غير مقدَّر') }}@if ($c->market)، {{ $c->market }}@endif @if ($c->positioning)، {{ $c->positioning }}@endif</small>
                <b class="mono">@if ($svcHid(['priceFrom', 'priceTo', 'currency']))السعر {{ FieldMask::TEXT }}@elseif ($c->price_from || $c->price_to){{ $svcNum($c->price_from) }}@if ($c->price_to && $c->price_to != $c->price_from) – {{ $svcNum($c->price_to) }}@endif @if ($c->currency){{ $c->currency }}@endif @else غير معلن@endif</b>
                <small>{{ implode('، ', array_filter([$c->billing, $c->free_tier ? 'باقة مجانية' : null, $c->trial_days ? $c->trial_days . ' يوم تجربة' : null])) }}</small>
                <div class="wq-fa">@foreach (['website' => 'الموقع', 'instagram' => 'إنستغرام', 'tiktok' => 'تيك توك', 'x_url' => 'إكس', 'linkedin' => 'لينكدإن', 'youtube' => 'يوتيوب', 'facebook' => 'فيسبوك', 'play' => 'Google Play', 'appstore' => 'App Store'] as $col => $nm)@if ($c->{$col})<a href="{{ hub_safe_url($c->{$col}) }}" target="_blank" rel="noopener">{{ $nm }}</a>@endif @endforeach</div></li>
        @endforeach</ul>
    @else<p class="wq-nil">لا منافس مرتبطاً بهذه الخدمة — اربطهم من حقل «من ينافسها» أو من سجل المنافس نفسه.</p>@endif
</section>
@endif
@if ($svcIdeas->isNotEmpty())
<section class="wq-sparks"><header class="wq-h"><h3>أفكار تطوّر هذه الخدمة</h3><a class="btn ghost xs" href="{{ route('innovation') }}">مركز الابتكار</a></header>
    <ul>@foreach ($svcIdeas as $i)<li><a href="{{ route('m.show', ['ideas', $i->id]) }}">{{ $i->title }}</a><small>{{ FieldMask::text('ideas', 'cat', $i->cat ?: '—') }}، {{ FieldMask::text('ideas', 'status', $i->status ?: '—') }}</small><b>{{ FieldMask::hidden('ideas', ['impact', 'confidence', 'ease']) ? 'التقدير ' . FieldMask::TEXT : ($i->iceScore() !== null ? 'ICE ' . $i->iceScore() : '—') }}</b></li>@endforeach</ul></section>
@endif
