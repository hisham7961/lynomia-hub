@use('App\Support\Platform\Modules\FieldMask')
{{-- بطاقةُ هوية المنتج: الكودُ الدائم برمزيه، والمعرفاتُ كلُّها، والقطعُ المملوكة،
     ومصدرُ كل حقلٍ إن جاء من الاستكشاف — وتسجيلُ قطعٍ جديدةٍ من هنا مباشرةً. --}}
@php
    // المعرّفاتُ نسخةٌ من حقول المنتج نفسِه: ما حُجب في الحقل يُحجب في معرّفه
    $pIds = \App\Support\Security\Identity::of('products', $row->id)->reject(fn ($i) => FieldMask::hidden('products',
        match ($i->kind) { 'lyn', 'sku', 'alias' => 'code', 'mpn' => 'mpn', default => 'barcode' }));
    $pNoCode = blank($row->code);
    $pAssets = ! hub_can(auth()->user(), 'assets', 'v') || FieldMask::hidden('assets', 'productId') ? collect()
        : FieldMask::rows('assets', hub_scope(\App\Models\Asset::query(), 'assets')->where('product_id', $row->id)
            ->when(! FieldMask::hidden('assets', 'code'), fn ($q) => $q->orderBy('code'))->orderBy('id')->get(['id', 'code', 'name', 'serial', 'status', 'holder_id']));
    $pHolders = hub_ref_labels('users', $pAssets->pluck('holder_id')->filter()->unique()->values()->all());
    $pDisc = data_get($row->meta, 'discovery');
    $pBar = $pNoCode ? null : \App\Support\Documents\Barcode::svg((string) $row->code, 40);
    $pQr = $pNoCode ? null : \App\Support\Documents\Qr::svg(route('products.code', $row->code), 150);
    $pCanReg = hub_can(auth()->user(), 'assets', 'a');
    $pCanMerge = \App\Support\Access\CompanyAuthority::byRole(auth()->user(), 'products', 'd');     // يمسّ منتجين، فلا تكفيه صلاحيةُ شركةٍ بعينها
@endphp

<section class="wq-dna" aria-label="بطاقة الهوية">
    @unless ($pNoCode)<div class="wq-qrb" title="امسح لفتح الطراز">{!! $pQr ?: '' !!}</div>@endunless
    <div><small>كودُ الطراز، ولكلِّ قطعةٍ منه كودُ عهدتها</small><b class="mono ltr">{{ FieldMask::text('products', 'code', $row->code) }}</b>@if ($pBar)<div class="wq-bar">{!! $pBar !!}</div>@endif
        <div class="wq-do">@if ($pCanReg && ! $pNoCode)<a class="btn p sm" href="{{ route('identity.center', ['q' => $row->code]) }}">＋ سجّل قطعاً من هذا الطراز</a>@endif
            @unless ($pNoCode)<a class="btn ghost sm" href="{{ route('identity.product.label', $row->id) }}">ملصق المنتج</a>@endunless</div></div>
    @if ($pIds->isNotEmpty())<dl>@foreach ($pIds as $rid)<div><dt>{{ \App\Support\Security\Identity::KINDS[$rid->kind] ?? $rid->kind }}@if ($rid->is_primary)، أساسي@endif @if ($rid->verified)، موثّق@endif @if ($rid->kind === 'alias')، كود سابق@endif</dt><dd class="mono"><bdi>{{ $rid->value }}</bdi>@if ($rid->source) <small>{{ $rid->source }}</small>@endif</dd></div>@endforeach</dl>@endif
</section>
@if ($pDisc)
<section class="wq-src"><h3>مصدر البيانات — الاستكشاف الخارجي @if ($pDisc['score'] ?? null)<small>ثقة {{ $pDisc['score'] }}٪</small>@endif</h3>
    <ul class="wq-bars">@foreach (($pDisc['confidence'] ?? []) as $f => $c)
        @php $fn = ['name' => 'الاسم', 'brand' => 'العلامة', 'manufacturer' => 'المصنّع', 'model' => 'الطراز', 'category' => 'التصنيف', 'origin' => 'المنشأ', 'image' => 'الصورة'][$f] ?? $f; @endphp
        <li><span>{{ $fn }}<small>{{ implode('، ', (array) data_get($pDisc, 'sources.' . $f, [])) }}</small></span><i style="--w:{{ (int) $c }}%"></i><b>{{ $c }}٪</b></li>@endforeach</ul>
    <p class="wq-nil">اقتراحٌ في {{ substr((string) ($pDisc['at'] ?? ''), 0, 10) }}، راجِعه ثم بدّل «التوثيق» إلى موثّق.@if ($pDisc['providers'] ?? null) المزوّدون: {{ collect($pDisc['providers'])->map(fn ($p) => ($p['label'] ?? $p['key']) . (($p['ok'] ?? false) ? ' ✓' : ' ✗'))->implode('، ') }}@endif</p></section>
@endif
<section class="wq-prj"><header class="wq-h"><h3>القطع المملوكة من هذا الطراز <small>{{ $pAssets->count() }}</small></h3>@if ($pAssets->count() > 1 && ! FieldMask::hidden('assets', 'code'))<a class="btn ghost sm" href="{{ route('identity.labels', ['ids' => $pAssets->pluck('id')->implode(',')]) }}">اطبع كل الملصقات</a>@endif</header>
    @if (FieldMask::hidden('assets', 'productId'))<p class="wq-nil">ربطُ القطع بطرازها {{ FieldMask::TEXT }}.</p>
    @elseif ($pAssets->isEmpty())<p class="wq-nil">لا قطع مسجَّلة بعد — سجّل الأولى من زر «سجّل قطعاً» أعلاه.</p>@else
    <ul class="wq-tagw">@foreach ($pAssets as $a)<li><a class="wq-tagb" href="{{ route('m.show', ['assets', $a->id]) }}"><bdi class="mono">{{ FieldMask::text('assets', 'code', $a->code) }}</bdi><b>{{ $a->holder_id ? ($pHolders[$a->holder_id] ?? '—') : FieldMask::text('assets', 'holderId', 'بلا حائز') }}</b></a><p>{{ FieldMask::text('assets', 'status', $a->status ?: '—') }}، <bdi class="mono">{{ hub_masked('assets', 'serial') ? '••••' : ($a->serial ?: 'بلا سيريال') }}</bdi></p>@unless (FieldMask::hidden('assets', 'code'))<div class="wq-fa"><a href="{{ route('custody.label', $a->id) }}">ملصق</a></div>@endunless</li>@endforeach</ul>@endif</section>
@if ($pCanMerge && $full->status !== 'مؤرشف بدمج')
    <details class="wq-more"><summary>دمجٌ في منتجٍ آخر</summary>
        <div class="wq-nil">إن كان هذا تكراراً: تُعاد إشارةُ قطعه ومعرفاته إلى الأصل، ويصير كودُه اسماً
            بديلاً — مسحُ ملصقٍ قديمٍ يفتح الصحيح. لا يُمحى شيء.</div>
        <form method="POST" action="{{ route('identity.merge', $row->id) }}" class="wq-do"
              data-confirm="دمجُ «{{ \Illuminate\Support\Str::limit($row->name, 40) }}» في المنتج المختار؟ قطعُه ومعرفاتُه ستُعاد إشارتها.">
            @csrf
            <label class="vh" for="mg-into">المنتج الأصل</label>
            <select class="inp" id="mg-into" name="into" required>
                <option value="">— اختر المنتج الأصل —</option>
                @foreach (hub_ref_options_scoped('products') as $pid => $pname)
                    @if ($pid !== $row->id)<option value="{{ $pid }}">{{ $pname }}</option>@endif
                @endforeach
            </select>
            <button class="btn dn sm">دمج</button>
        </form>
    </details>
@endif
