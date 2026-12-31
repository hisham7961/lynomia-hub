{{-- الباقات والتسعير: بطاقاتٌ لا صفوف — كل خدمةٍ بوجهها وباقاتها وهامشها وموقعها من السوق --}}
@use('App\Support\Platform\Modules\FieldMask')
@php
    $pr = \App\Support\Finance\Pricing::all((bool) request()->query('fresh'));
    $noMargin = FieldMask::hidden('plans', 'price') || ! \App\Support\Finance\Pricing::seesCost();
@endphp


@if (count($pr['insights']))
<section class="wq-calls">
    <header class="wq-h"><h3>ما يستحق قراراً</h3><a class="btn ghost xs" href="{{ route('m.index', 'plans') }}?fresh=1">أعد الحساب</a></header>
    <ul>@foreach (array_slice($pr['insights'], 0, 12) as $i)<li class="{{ $i['tone'] === 'bad' ? 'late' : 'soon' }}"><b>{{ $i['title'] }}</b><span>{{ $i['what'] }}</span><small>{{ $i['why'] }}</small></li>@endforeach</ul>
</section>
@endif

@forelse ($pr['catalog'] as $s)
@php $mk = $s['market']; $span = $mk['n'] && $mk['min'] !== null; @endphp
<section class="wq-svc">
    <header>
        @if ($s['logo'])<img src="{{ route('file.show', $s['logo']) }}" alt="" loading="lazy">@endif
        <div><h3>{{ $s['service'] }}</h3><p>{{ $s['kind'] ?: 'خدمة' }}{{ $s['appName'] ? '، ' . $s['appName'] : '' }}@if ($s['opex'] !== null)، تشغيلٌ شهري {{ number_format($s['opex'], 0) }} {{ $s['opexCur'] ?: setting('app.currency', 'د.ك') }}@endif، {{ count($s['plans']) }} باقات</p></div>
            {{-- الشرطُ يقبل الحالتين: نطاقٌ قابلٌ للمقارنة **أو** منافسون خارجه.
                 كان مشروطاً بـ`n` وحده (عددُ المنافسين بعملتنا)، فخدمةٌ كلُّ
                 منافسيها بعملةٍ أخرى تُخفي البطاقةَ كلَّها — ويُقرأ غيابُها
                 «لا منافس» بينما الحقيقةُ «منافسون لا يُقارَنون عدديّاً». --}}
            @if ($span || ($mk['others'] ?? 0))
            <div class="wq-ruler">
                @if ($span)
                    @php $lo = (float) $mk['min']; $hi = (float) $mk['max']; $ours = collect($s['plans'])->filter(fn ($p) => ! $p['free'] && $p['price'] !== null && \App\Support\Finance\Currency::same($p['currency'] ?: $mk['currency'], $mk['currency']));
                         $a = min($lo, (float) ($ours->min('price') ?? $lo)); $z = max($hi, (float) ($ours->max('price') ?? $hi)); $w = max(0.01, $z - $a); @endphp
                    {{-- العملةُ مُعلَنةٌ لا مُضمَرة: النطاقُ يُحسب داخل عملةِ باقتنا وحدها --}}
                    <div class="wq-rule-l" aria-hidden="true"><i style="--a:{{ round(($lo - $a) / $w * 100, 1) }}%;--z:{{ round(max(2, ($hi - $lo) / $w * 100), 1) }}%"></i>@foreach ($ours as $p)<b style="--a:{{ round(($p['price'] - $a) / $w * 100, 1) }}%"></b>@endforeach</div>
                    <small>نطاق السوق {{ number_format($lo, 0) }} — {{ number_format($hi, 0) }} {{ $mk['currency'] }} ({{ $mk['n'] }} منافسين)، والنقاط باقاتنا</small>
                @endif
                @if ($mk['others'] ?? 0)<small title="لا محرّك تحويل في النظام — منافسٌ بعملةٍ أخرى لا يُقارَن عدديّاً">{{ $mk['others'] }} منافساً بعملةٍ أخرى خارج المقارنة</small>@endif
            </div>
            @endif
    </header>
    <div class="wq-plans">
    @foreach ($s['plans'] as $p)
        <article class="{{ $p['belowCost'] ? 'under' : ($p['free'] ? 'free' : '') }}">
            <h4>{{ $p['name'] }}@if ($p['status'] && $p['status'] !== 'نشطة') <span class="bdg">{{ $p['status'] }}</span>@endif</h4>
            <p class="wq-price">@if ($p['free'])<b>مجانية</b>@elseif ($p['price'] === null)<b class="z">{{ FieldMask::text('plans', 'price', 'بلا سعر') }}</b>@else<b>{{ number_format($p['price'], $p['price'] == (int) $p['price'] ? 0 : 2) }}</b><span>{{ $p['currency'] ?: setting('app.currency', 'د.ك') }}{{ $p['cycle'] ? ' / ' . $p['cycle'] : '' }}</span>@endif</p>
            <div class="wq-mar">@if ($p['belowCost'])<span class="late" title="تكلفة الوحدة أعلى من السعر">تحت التكلفة</span>
                @elseif ($p['margin'] !== null)<i style="--w:{{ max(2, min(100, $p['margin'])) }}%" class="{{ $p['margin'] < 20 ? 'soon' : '' }}"></i><span>هامش {{ $p['margin'] }}٪</span>
                @elseif (! $p['free'] && $noMargin)<i class="unk"></i><span>الهامش {{ FieldMask::TEXT }}</span>
                @elseif (! $p['free'])<i class="unk"></i><span title="لا تكلفة وحدة مسجَّلة">بلا هامش معروف</span>@endif</div>
            @if ($p['dir'] === 'up' || $p['dir'] === 'down' || ($p['staleDays'] !== null && $p['staleDays'] > 730) || $p['market'])
                <p class="wq-pm">@if ($p['dir'] === 'up')▲ رُفع من {{ $p['prev'] }}@elseif ($p['dir'] === 'down')▼ خُفض من {{ $p['prev'] }}@endif @if ($p['staleDays'] !== null && $p['staleDays'] > 730)<span title="آخر تغيير {{ substr((string) $p['changedAt'], 0, 10) }}">ثابتٌ سنتين</span>@endif @if ($p['market'])<span>{{ $p['market'] }}</span>@endif</p>
            @endif
            @if (count($p['features']))<ul>@foreach (array_slice($p['features'], 0, 6) as $f)<li>{{ $f }}</li>@endforeach</ul>@endif
            @if (count($p['limits']))<p><b>الحدود:</b> {{ implode('، ', array_slice($p['limits'], 0, 4)) }}</p>@endif
            @if ($p['addons'])<p><b>إضافات:</b> {{ \Illuminate\Support\Str::limit($p['addons'], 70) }}</p>@endif
            @if ($p['discounts'])<p><b>خصومات:</b> {{ \Illuminate\Support\Str::limit($p['discounts'], 70) }}</p>@endif
            <a class="btn ghost xs" href="{{ route('m.show', ['plans', $p['id']]) }}">افتح الباقة</a>
        </article>
    @endforeach
    </div>
    @if (count($s['rivals']))
        <ul class="wq-riv" aria-label="منافسون على الخدمة نفسها">
        @foreach ($s['rivals'] as $c)
            <li><div><a href="{{ route('m.show', ['competitors', $c['id']]) }}">{{ $c['name'] }}</a>@if ($c['pos'])<small>{{ \Illuminate\Support\Str::limit($c['pos'], 40) }}</small>@endif
                    <b class="mono">@if ($c['from'] === null && $c['to'] === null){{ FieldMask::text('competitors', ['priceFrom', 'priceTo'], 'بلا سعر معلن') }}@else{{ number_format((float) ($c['from'] ?? $c['to']), 0) }}@if ($c['to'] && $c['from'] && $c['to'] != $c['from']) — {{ number_format((float) $c['to'], 0) }}@endif {{ $c['currency'] ?: '' }}@endif</b>
                    @if ($c['billing'] || $c['free'] || $c['trial'])<small>{{ implode('، ', array_filter([$c['billing'], $c['free'] ? 'باقة مجانية' : null, $c['trial'] ? 'تجربة ' . $c['trial'] . ' يوماً' : null])) }}</small>@endif</div>
                <p class="us"><small>ميزتنا</small>{{ FieldMask::text('competitors', 'ourEdge', \Illuminate\Support\Str::limit((string) $c['ourEdge'], 60) ?: '—') }}</p>
                <p><small>ميزته</small>{{ FieldMask::text('competitors', 'theirEdge', \Illuminate\Support\Str::limit((string) $c['theirEdge'], 60) ?: '—') }}</p></li>
        @endforeach
        </ul>
    @endif
</section>
@empty
    <div class="wq-first"><span class="wq-env" aria-hidden="true"></span><p><b>لا باقات بعد</b>أضِف باقةً واربطها بخدمةٍ ليظهر الكتالوج بهامشه ومقارنته.</p></div>
@endforelse
<details class="wq-panel"><summary>من أين تأتي الأرقام؟</summary><div class="wq-pb"><p class="wq-nil">الهامش = (السعر − تكلفة الوحدة) ÷ السعر، من حقل «التكلفة التقديرية» في الباقة. ونطاق السوق من أسعار المنافسين المرتبطين بالخدمة ذاتها. والشعار من تطبيق مشروع الخدمة.<br>املأ «تكلفة الوحدة» و«السعر السابق» و«تاريخ تغيير السعر» و«السوق المستهدف»، واربط منافسيك بالخدمة.</p></div></details>
