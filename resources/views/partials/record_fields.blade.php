{{-- بياناتُ السجل: المملوءُ أولاً في عمودين، والخالي مطويٌّ باسمه — كان خمسةٌ وعشرون «—» يدفن الحقائقَ الأربع.
     $def · $module · $row · $labels · $skip (مفاتيحُ محجوبةٌ إضافية، اختياريّ). القناعُ `hide` لا يُطبع أصلاً. --}}
@php
    $rfU = auth()->user(); $rfFull = []; $rfNil = [];
    foreach ($def['fields'] as $f) {
        $m = hub_field_mode($rfU, $module, $f['key']);
        if ($m === 'hide' || in_array($f['key'], $skip ?? [], true)) continue;
        $v = $row->{$f['col']} ?? null;
        // حقلٌ مقنَّعٌ لا يُقال إنه خالٍ أو مملوء: يبقى في موضعه
        if ($m === '' && ($v === null || $v === '' || $v === [] || $v === '[]')) $rfNil[] = $f['label'];
        else $rfFull[] = $f;
    }
    $rfCustom = [];
    foreach (hub_custom_fields($module) as $cf) {
        $cv = data_get($row->custom, $cf['key']);
        if ($cv === null || $cv === '') $rfNil[] = $cf['label']; else $rfCustom[] = [$cf, $cv];
    }
@endphp
<dl class="detail two">
    @foreach ($rfFull as $f)
        <div class="drow {{ in_array($f['type'], ['ta', 'tags', 'file', 'img'], true) ? 'wide' : '' }}">
            <dt>{{ $f['label'] }}</dt>
            <dd>@include('partials._display', ['f' => $f, 'row' => $row, 'labels' => $labels, 'ctx' => 'show'])</dd>
        </div>
    @endforeach
    @foreach ($rfCustom as [$cf, $cv])
        <div class="drow">
            <dt>{{ $cf['label'] }} <span class="sub">· مخصص</span></dt>
            <dd>@if (($cf['type'] ?? '') === 'bool'){{ $cv ? '✓ نعم' : 'لا' }}@elseif (($cf['type'] ?? '') === 'ref'){{ hub_ref_labels($cf['ref'], [$cv])[$cv] ?? $cv }}@else{{ $cv }}@endif</dd>
        </div>
    @endforeach
</dl>
@if ($rfNil)
    <details class="nilf">
        <summary>حقولٌ بلا قيمة <span class="bdg g">{{ count($rfNil) }}</span></summary>
        <div class="nilf-list">@foreach ($rfNil as $l)<span>{{ $l }}</span>@endforeach
            @if (hub_can($rfU, $module, 'e') && ! $row->trashed())<a class="btn ghost xs" href="{{ route('m.edit', [$module, $row->id]) }}">أكملها</a>@endif
        </div>
    </details>
@endif
