{{-- بياناتُ السجل مركَّبةً بحسب ما هي: الأرقامُ أرقامٌ كبيرة، والتواريخُ خطٌّ مرتَّبٌ عليه اليوم، والمراجعُ جهاتٌ تُفتح،
     والنعم/لا مصابيح، والنصُّ الطويلُ قراءة، وما بقي حقائقُ في سطورها. والخالي مطويٌّ باسمه.
     $def · $module · $row · $labels · $skip (مفاتيحُ محجوبةٌ إضافية، اختياريّ). القناعُ `hide` لا يُطبع أصلاً. --}}
@php
    $rfU = auth()->user(); $rf = ['num' => [], 'at' => [], 'ref' => [], 'bool' => [], 'read' => [], 'pic' => [], 'word' => []]; $rfNil = [];
    foreach ($def['fields'] as $f) {
        $m = hub_field_mode($rfU, $module, $f['key']);
        if ($m === 'hide' || in_array($f['key'], $skip ?? [], true)) continue;
        $v = $row->{$f['col']} ?? null;
        // مهمّةٌ بيد موظفٍ رقميّ ليست بلا مسؤول
        if ($f['key'] === 'assigneeId' && blank($v) && isset($labels['_digital'][$row->assignee_deployment_id ?? ''])) { $rf['word'][] = $f; continue; }
        // حقلٌ مقنَّعٌ لا يُقال إنه خالٍ أو مملوء: يبقى في موضعه
        if ($m === '' && ($v === null || $v === '' || $v === [] || $v === '[]')) { $rfNil[] = $f['label']; continue; }
        $k = match ($f['type']) { 'num', 'big' => 'num', 'date', 'dt' => 'at', 'ref' => 'ref', 'bool' => 'bool', 'ta' => 'read', 'file', 'img' => 'pic', default => 'word' };
        if ($k === 'at' && ! strtotime((string) $v)) $k = 'word';
        if ($k === 'num' && ! is_numeric($v)) $k = 'word';
        $rf[$k][] = $f;
    }
    usort($rf['at'], fn ($a, $b) => strcmp((string) $row->{$a['col']}, (string) $row->{$b['col']}));
    $rfNow = now()->toDateString(); $rfSeen = false;
    $rfCustom = [];
    foreach (hub_custom_fields($module) as $cf) {
        $cv = data_get($row->custom, $cf['key']);
        if ($cv === null || $cv === '') $rfNil[] = $cf['label']; else $rfCustom[] = [$cf, $cv];
    }
@endphp
<div class="rf">
@if ($rf['num'])
    <dl class="rf-num">@foreach ($rf['num'] as $f)<div class="drow"><dt>{{ $f['label'] }}</dt><dd>@include('partials._display', ['f' => $f, 'row' => $row, 'labels' => $labels, 'ctx' => 'show'])</dd></div>@endforeach</dl>
@endif
@if ($rf['at'])
    <dl class="rf-at">
    @foreach ($rf['at'] as $f)
        @php $rfD = substr((string) $row->{$f['col']}, 0, 10); $rfPast = $rfD < $rfNow; @endphp
        @if (! $rfPast && ! $rfSeen && count($rf['at']) > 1)@php $rfSeen = true; @endphp<div class="now" aria-hidden="true"><dt>اليوم</dt></div>@endif
        <div class="drow {{ $rfPast ? 'past' : '' }}"><dt>{{ $f['label'] }}</dt><dd>@include('partials._display', ['f' => $f, 'row' => $row, 'labels' => $labels, 'ctx' => 'show'])<small>{{ $rfD === $rfNow ? 'اليوم' : \Illuminate\Support\Carbon::parse($rfD)->diffForHumans(now()->startOfDay(), ['syntax' => \Carbon\CarbonInterface::DIFF_RELATIVE_TO_NOW]) }}</small></dd></div>
    @endforeach
    </dl>
@endif
@if ($rf['ref'])
    <dl class="rf-ref">
    @foreach ($rf['ref'] as $f)
        @php $rfL = hub_mod_look($f['ref']); $rfV = $row->{$f['col']}; $rfName = is_string($rfV) ? ($labels[$f['key']][$rfV] ?? null) : null;
            // الرابطُ لمن يملك وحدةَ الطرف الآخر؛ والاسمُ المقنَّع «—» لا يُربط
            $rfGo = empty($f['multi']) && $rfName && $rfName !== '—' && $f['ref'] !== 'users' && $f['ref'] !== 'roles' && hub_mod($f['ref']) && hub_can($rfU, $f['ref'], 'v'); @endphp
        <div class="drow" style="--mh:{{ $rfL['color'] }}"><i aria-hidden="true">{{ in_array($f['ref'], ['users', 'hr'], true) && $rfName ? mb_substr(preg_replace('/[^\p{L}]+/u', '', $rfName), 0, 1) : $rfL['icon'] }}</i><dt>{{ $f['label'] }}</dt>
            <dd>@if ($rfGo)<a href="{{ route('m.show', [$f['ref'], $rfV]) }}">{{ $rfName }}</a>@else @include('partials._display', ['f' => $f, 'row' => $row, 'labels' => $labels, 'ctx' => 'show'])@endif</dd></div>
    @endforeach
    </dl>
@endif
@if ($rf['word'] || $rfCustom)
<dl class="detail rf-word">
    @foreach ($rf['word'] as $f)
        <div class="drow {{ $f['type'] === 'tags' ? 'wide' : '' }}">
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
@endif
@if ($rf['bool'])
    <dl class="rf-lamp">@foreach ($rf['bool'] as $f)<div class="drow {{ $row->{$f['col']} ? 'lit' : '' }}"><dt>{{ $f['label'] }}</dt><dd>{{ $row->{$f['col']} ? 'نعم' : 'لا' }}</dd></div>@endforeach</dl>
@endif
@if ($rf['pic'])
    <dl class="rf-pic">@foreach ($rf['pic'] as $f)<div class="drow"><dt>{{ $f['label'] }}</dt><dd>@include('partials._display', ['f' => $f, 'row' => $row, 'labels' => $labels, 'ctx' => 'show'])</dd></div>@endforeach</dl>
@endif
@if ($rf['read'])
    <dl class="rf-read">@foreach ($rf['read'] as $f)<div class="drow"><dt>{{ $f['label'] }}</dt><dd>@include('partials._display', ['f' => $f, 'row' => $row, 'labels' => $labels, 'ctx' => 'show'])</dd></div>@endforeach</dl>
@endif
</div>
@if ($rfNil)
    <details class="nilf">
        <summary>حقولٌ بلا قيمة <span class="bdg g">{{ count($rfNil) }}</span></summary>
        <div class="nilf-list">@foreach ($rfNil as $l)<span>{{ $l }}</span>@endforeach
            @if (hub_can($rfU, $module, 'e') && ! $row->trashed() && ! \App\Support\Platform\Modules\RecordDesk::settled($module, $row))<a class="btn ghost xs" href="{{ route('m.edit', [$module, $row->id]) }}">أكملها</a>@endif
        </div>
    </details>
@endif
