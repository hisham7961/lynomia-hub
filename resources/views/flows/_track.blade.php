{{-- المسارُ محطاتٌ موصولة: المحفّز ثم الشرط ثم الإجراءات، واختيارُ محطةٍ يفتح تفصيلَها. $flow · $mark = [فهرس الإجراء => ok|bad] · $users (اختياري) --}}
@php
    $tkDef = hub_mod($flow->module); $tkN = 'fl' . $flow->id; $mark = $mark ?? [];
    $tkOps = ['eq' => 'يساوي', 'has' => 'يحوي', 'gt' => 'أكبر من', 'lt' => 'أصغر من'];
    $tkAct = ['notify' => ['🔔', 'إشعار', 'violet'], 'tg' => ['📨', 'تلجرام', 'azure'], 'mail' => ['✉️', 'بريد', 'azure'], 'task' => ['✅', 'إنشاء مهمة', 'teal'], 'set' => ['✏️', 'تعيين حقل', 'orchid'], 'digital' => ['🤖', 'عمل لموظف رقمي', 'teal']];
    $tkF = collect($tkDef['fields'] ?? [])->pluck('label', 'key');
    $tk = [['id' => $tkN . 't', 'hue' => 'petrol', 'ic' => '⚡', 'k' => 'عندما', 't' => \App\Support\Platform\HubEvents::label($flow->event) . ($flow->status_to ? ' إلى «' . $flow->status_to . '»' : ''),
        'rows' => array_filter(['الحدث' => \App\Support\Platform\HubEvents::label($flow->event), 'الحالة الهدف' => $flow->status_to, 'الوحدة' => trim(($tkDef['icon'] ?? '') . ' ' . ($tkDef['label'] ?? $flow->module))])]];
    if ($flow->cond_field) $tk[] = ['id' => $tkN . 'c', 'hue' => 'amber', 'ic' => '🔀', 'k' => 'بشرط', 't' => ($tkF[$flow->cond_field] ?? $flow->cond_field) . ' ' . ($tkOps[$flow->cond_op] ?? '=') . ' ' . $flow->cond_value,
        'rows' => ['الحقل' => $tkF[$flow->cond_field] ?? $flow->cond_field, 'المقارنة' => $tkOps[$flow->cond_op] ?? '=', 'القيمة' => (string) $flow->cond_value]];
    foreach ((array) $flow->actions as $i => $a) {
        [$ic, $nm, $hu] = $tkAct[$a['type'] ?? ''] ?? ['▶️', $a['type'] ?? '—', 'graphite'];
        $to = $a['to'] ?? null; $as = $a['assignee'] ?? null;
        $tk[] = ['id' => $tkN . 'a' . $i, 'hue' => $hu, 'ic' => $ic, 'k' => 'افعل', 't' => $nm, 'mark' => $mark[$i] ?? null,
            'rows' => array_filter(['النص' => (string) ($a['text'] ?? $a['title'] ?? ''), 'إلى' => $to === 'owners' ? 'المالكون والمعتمدون' : ($to ? ($users[$to] ?? 'مستخدم محدد') : ($a['to_email'] ?? '')),
                'المسؤول' => $as ? ($users[$as] ?? 'مستخدم محدد') : '', 'الحقل' => isset($a['field']) ? ($tkF[$a['field']] ?? $a['field']) : '', 'القيمة' => isset($a['value']) ? (string) $a['value'] : ''], fn ($x) => $x !== '')];
    }
@endphp
<div class="tc-track {{ $flow->enabled ? '' : 'off' }}" data-tc-set="{{ $tk[0]['id'] }}">
    <ol>@foreach ($tk as $s)<li class="{{ 'h-' . $s['hue'] }}"><a href="#{{ $s['id'] }}" data-tc-pick="{{ $s['id'] }}"><i aria-hidden="true">{{ $s['ic'] }}</i><span><small>{{ $s['k'] }}</small><b>{{ \Illuminate\Support\Str::limit($s['t'], 54) }}</b>@if (! empty($s['mark']))<em class="{{ $s['mark'] === 'ok' ? 'good' : 'bad' }}">{{ $s['mark'] === 'ok' ? 'نجح' : 'تعثّر' }}</em>@endif</span></a></li>@endforeach</ol>
    @foreach ($tk as $s)
        <dl id="{{ $s['id'] }}" data-tc-panel="{{ $s['id'] }}" class="{{ 'h-' . $s['hue'] }}">@forelse ($s['rows'] as $k => $v)<div><dt>{{ $k }}</dt><dd>{{ $v }}</dd></div>@empty<div><dd>لا تفاصيل إضافية لهذه المحطة.</dd></div>@endforelse</dl>
    @endforeach
</div>
