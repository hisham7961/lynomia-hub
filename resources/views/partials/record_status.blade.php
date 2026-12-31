{{-- شريطُ الحالة: موضعُ السجل بين حالات وحدته، وتغييرُها بضغطةٍ لمن يملكها — كان التغييرُ يتطلّب فتحَ النموذج كلِّه.
     يمرّ بمسار `m.status` نفسِه (كانبان) فتبقى حرّاسُه كلُّها؛ وما لا يُكتب مباشرةً يُعرض ولا يُضغط. --}}
@php
    $sf = hub_status_field($module); $sOpts = (method_exists($row, 'statusChoices') ? $row->statusChoices() : null) ?? (array) ($sf['options'] ?? []); $sU = auth()->user();
    $sCur = $sf ? (string) ($row->{$sf['col']} ?? '') : '';
    $sSee = $sf && hub_field_mode($sU, $module, $sf['key']) === '';
    $sEdit = $sSee && empty($sf['locked']) && ! $row->trashed() && ! hub_block_if_queued($module, 'e')
        && ! isset(\App\Support\Platform\DecisionFields::MAP[$module])
        // وحداتٌ لها سكّةُ أفعالٍ (اعتمادٌ/تحويلٌ/استلام): حالتُها تُشتقّ من الفعل لا تُضغط
        && ! in_array($module, ['quotes', 'purchases', 'fin', 'contracts', 'stockmv'], true)
        && (hub_can($sU, $module, 'e') || ($module === 'tasks' && (string) ($row->assignee_id ?? '') === (string) $sU->id));
@endphp
@if ($sSee && $module !== 'approvals' && count($sOpts) > 1 && count($sOpts) <= 9 && $sCur !== '')
<div class="stn one">
    <header><b>{{ $sf['label'] }}</b><span>{{ $sEdit ? 'اضغط محطةً لتغييرها' : $sCur }}</span></header>
    <ol role="group" aria-label="{{ $sf['label'] }}" @if ($sEdit) data-stage="{{ route('m.status', [$module, $row->id]) }}" @endif>
        @foreach ($sOpts as $o)
            @php $sVia = $def['status_via_action'][$o] ?? null; $sOn = $o === $sCur; @endphp
            <li><button type="button" class="{{ $sOn ? 'on' : '' }}" data-v="{{ $o }}" @if ($sOn) aria-current="true" @endif
                @disabled(! $sOn && (! $sEdit || $sVia)) @if ($sVia) title="{{ $sVia }}" @endif><i aria-hidden="true"></i><em>{{ $o }}</em></button></li>
        @endforeach
    </ol>
</div>
@endif
