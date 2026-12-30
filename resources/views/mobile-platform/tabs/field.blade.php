{{-- الملفات والماسح والتتبّع (§40–42): حالةٌ وتجميعٌ فقط — **لا مراقبة**. لا أسماءَ ملفاتٍ،
     ولا صورَ مسحٍ، و**لا نقاطَ موقعٍ ولا مساراتٍ قطّ** (تجميعٌ وموافقةٌ لا إحداثيّات). --}}
@php $av = $files['av']; $cs = $tracking['consent']; $csT = $cs['with'] + $cs['without']; @endphp
<div class="tc-trio">
    {{-- الملفات (§40) — قدرةٌ + فحصُ فيروساتٍ تجميعاً (لا أسماء) --}}
    <section class="{{ $files['implemented'] ? 't-ok' : 't-bad' }}">
        <header class="h-sky"><h3>الملفات</h3><b>{{ number_format($av['total']) }}</b><span>مرفقاً (كلُّ الوحدات)</span></header>
        <p><span class="tc-lamp">{{ $files['implemented'] ? 'مُنفَّذ' : 'غائب' }}</span> رفعٌ مُقطَّع وتنزيلٌ مُصرَّح</p>
        <ul class="tc-av">
            @foreach ([['clean', 'سليم', 't-ok'], ['pending', 'معلّق', 't-wn'], ['infected', 'مصاب', 't-bad'], ['error', 'خطأُ فحص', 't-g']] as [$k, $l, $t])
                <li class="{{ $t }}" style="--w:{{ $av[$k] ? max(1, round($av[$k] * 100 / $av['total'])) : 0 }}%"><span>{{ $l }}</span><b>{{ number_format($av[$k]) }}</b></li>
            @endforeach
        </ul>
        <small>قرصٌ خاصٌّ {{ $files['private_only'] ? 'فقط، بتوقيعٍ مؤقّت' : '— لا' }}@if ($files['infected_blocked'])، والمصابُ محجوبٌ (٤٢٣) تلقائيّاً@endif.</small>
    </section>
    {{-- الماسح (§41) — قدرةٌ فقط، لا صورَ ولا مراقبة --}}
    <section class="{{ $scanner['implemented'] ? 't-ok' : 't-bad' }}">
        <header class="h-aqua scan"><h3>الماسح</h3><span>حلُّ الهويّة من باركود أو رمز</span></header>
        <p><span class="tc-lamp">{{ $scanner['implemented'] ? 'مُنفَّذ' : 'غائب' }}</span> <span class="mono ltr">identity/resolve</span></p>
        <p>يُعيد استعمال {{ $scanner['reuses'] }}</p>
        <small>لا يخزّن صوراً ولا يراقب.</small>
    </section>
    {{-- التتبّع (§42) — تجميعٌ وموافقةٌ فقط، لا نقاطَ ولا مساراتٍ قطّ --}}
    <section class="{{ $tracking['implemented'] ? 't-ok' : 't-bad' }}">
        <header class="h-orchid"><h3>تتبّعُ الموقع الميدانيّ</h3><b>{{ number_format($tracking['sessions']['active']) }}</b><span>جلساتٌ نشطة، و{{ number_format($tracking['sessions']['ended']) }} منتهية</span></header>
        <p><span class="tc-lamp">{{ $tracking['implemented'] ? 'مُنفَّذ' : 'غائب' }}</span> @if ($tracking['consent_required'])لا تتبّعَ بلا إقرار@endif</p>
        <ul class="tc-av">
            <li class="t-ok" style="--w:{{ $csT ? round($cs['with'] * 100 / $csT) : 0 }}%"><span>بموافقة</span><b>{{ number_format($cs['with']) }}</b></li>
            <li class="{{ $cs['without'] > 0 ? 't-bad' : 't-g' }}" style="--w:{{ $csT ? round($cs['without'] * 100 / $csT) : 0 }}%"><span>بلا موافقة</span><b>{{ number_format($cs['without']) }}</b></li>
        </ul>
        @if ($cs['without'] > 0)<p><span class="bdg bad">شذوذ</span> جلساتٌ بلا ختمِ موافقة — يجب أن تكون صفراً.</p>@endif
        <small><b>لا مراقبة:</b> أعدادٌ وموافقةٌ فقط — لا إحداثيّاتٍ ولا مساراتٍ ولا نقاطَ موقعٍ قطّ.</small>
    </section>
</div>
