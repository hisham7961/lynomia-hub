{{-- مقياس واحد — يتوقع: $p (بادئة a|b) $catalog، و$sel اختيارياً للتعديل --}}
@php
    $sel = $sel ?? [];
    // أعضاء المعادلة قد تصل مصفوفاتٍ من صفٍّ مشوّه — والنموذج لا يسقط بسببها
    $selMod = hub_str($sel['module'] ?? '');
    $selAgg = hub_str($sel['agg'] ?? '');
    $selCol = hub_str($sel['col'] ?? '');
    $selSt  = hub_str($sel['st'] ?? '');
    // خيارات العمود والحالة تُطبع من الخادم عند التعديل: لولا ذلك لبقيت القوائم
    // فارغةً حتى يلمس المستخدم قائمة الوحدة، فيُحفظ المؤشر بمقياسٍ منزوع العمود
    $figs = $figures ?? [];
    $byFigure = $selAgg === 'figure';
    $selCat = $catalog[$selMod] ?? ['nums' => [], 'states' => []];
@endphp
<div class="fg">
    <div class="fld">
        <label for="{{ $p }}-agg">الحساب</label>
        <select class="inp" id="{{ $p }}-agg" name="{{ $p }}_agg">
            @foreach (['count' => 'عدد السجلات', 'sum' => 'مجموع عمود', 'avg' => 'متوسط عمود'] as $v => $lbl)
                <option value="{{ $v }}" @selected($selAgg === $v)>{{ $lbl }}</option>
            @endforeach
            @if ($figs || $byFigure)<option value="figure" @selected($byFigure)>رقم من مبيعات الشركة أو دفاترها</option>@endif
        </select>
    </div>
    @if ($figs || $byFigure)
        <div class="fld" data-by="figure" @if (! $byFigure) hidden @endif>
            <label for="{{ $p }}-fig">الرقم</label>
            <select class="inp" id="{{ $p }}-fig" name="{{ $p }}_fig">
                @foreach ($figs as $key => $o)<option value="{{ $key }}" @selected($byFigure && $selCol === $key)>{{ $o['label'] }}</option>@endforeach
            </select>
        </div>
        <div class="fld" data-by="figure" @if (! $byFigure) hidden @endif>
            <label for="{{ $p }}-company">الشركة</label>
            <select class="inp" id="{{ $p }}-company" name="{{ $p }}_company">
                @foreach (array_replace(...array_values(array_column($figs, 'companies')) ?: [[]]) as $id => $name)<option value="{{ $id }}" @selected(hub_str($sel['company'] ?? '') === $id)>{{ $name }}</option>@endforeach
            </select>
        </div>
        <div class="fld" data-by="figure" @if (! $byFigure) hidden @endif>
            <label for="{{ $p }}-span">الفترة</label>
            <select class="inp" id="{{ $p }}-span" name="{{ $p }}_span">
                @foreach (\App\Support\Insights\FigureKpi::SPANS as $v => $lbl)<option value="{{ $v }}" @selected(hub_str($sel['span'] ?? '') === $v)>{{ $lbl }}</option>@endforeach
            </select>
        </div>
    @endif
    <div class="fld" data-by="rows" @if ($byFigure) hidden @endif>
        <label for="{{ $p }}-module">الوحدة</label>
        <select class="inp" id="{{ $p }}-module" name="{{ $p }}_module" data-kpimod="{{ $p }}">
            <option value="">— اختر وحدة —</option>
            @foreach ($catalog as $mk => $c)
                <option value="{{ $mk }}" @selected($selMod === $mk)>{{ $c['label'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="fld" data-by="rows" @if ($byFigure) hidden @endif>
        <label for="{{ $p }}-col">العمود (للمجموع/المتوسط)</label>
        <select class="inp" id="{{ $p }}-col" name="{{ $p }}_col">
            <option value="">—</option>
            @foreach ($selCat['nums'] ?? [] as $n)
                <option value="{{ $n['key'] }}" @selected($selCol === $n['key'])>{{ $n['label'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="fld" data-by="rows" @if ($byFigure) hidden @endif>
        <label for="{{ $p }}-st">فلتر الحالة (اختياري)</label>
        <select class="inp" id="{{ $p }}-st" name="{{ $p }}_st">
            <option value="">كل الحالات</option>
            @foreach ($selCat['states'] ?? [] as $s)
                <option value="{{ $s }}" @selected($selSt === $s)>{{ $s }}</option>
            @endforeach
        </select>
    </div>
</div>

<script @cspNonce>
window.KPICAT = window.KPICAT || @json(collect($catalog)->map(fn ($c) => ['nums' => $c['nums'], 'states' => $c['states']]));
function kpiSync(p) {
    var mod = document.getElementById(p + '-module').value;
    var col = document.getElementById(p + '-col'), st = document.getElementById(p + '-st');
    col.innerHTML = '<option value="">—</option>';
    st.innerHTML = '<option value="">كل الحالات</option>';
    var c = window.KPICAT[mod];
    if (!c) return;
    (c.nums || []).forEach(function (n) { col.insertAdjacentHTML('beforeend', '<option value="' + n.key + '">' + n.label + '</option>'); });
    (c.states || []).forEach(function (s) { st.insertAdjacentHTML('beforeend', '<option value="' + s + '">' + s + '</option>'); });
}
// مستمِعٌ لا سمةُ onchange (السياسةُ الصارمة تحجب السمات) — لكلِّ مقياسٍ حقلُ وحدته
document.getElementById(@json($p . '-module')).addEventListener('change', function () { kpiSync(@json($p)); });
document.getElementById(@json($p . '-agg')).addEventListener('change', function () {
    var by = this.value === 'figure' ? 'figure' : 'rows';
    this.closest('.fg').querySelectorAll('[data-by]').forEach(function (f) { f.hidden = f.dataset.by !== by; });
});
</script>
