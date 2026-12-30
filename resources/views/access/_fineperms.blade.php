{{-- الصلاحيّاتُ الدقيقةُ والراياتُ الفعّالة (Permissions 360 · م3): من PermissionInspector::finePerms/flags —
     القرارُ من hub_can/hub_flag أنفسِهما، ورقابةُ الاتصالاتِ بحكمِها الحقيقيّ (ليست موروثةً للمالك آليّاً). --}}
@php $fOn = collect($fine)->where('granted', true); $fOff = collect($fine)->where('granted', false); @endphp
<div class="ax-h"><h3>الراياتُ الفعّالة</h3><small>{{ collect($flags)->where('granted', true)->count() }} من {{ count($flags) }} ممنوحة</small></div>
<ul class="ax-f">
    @foreach (collect($flags)->sortByDesc('granted') as $fl)
        <li class="{{ $fl['granted'] ? 'on' : '' }}"><div><b>{{ $fl['label'] }}</b><small>{{ $fl['granted'] ? 'ممنوحة' : 'غير ممنوحة' }}@if ($fl['risky'])، <span class="hot">حسّاسة</span>@endif <bdi class="mono">{{ $fl['key'] }}</bdi></small></div></li>
    @endforeach
</ul>
<div class="ax-h"><h3>الصلاحيّاتُ الدقيقة</h3><small>{{ $fOn->count() }} ممنوحة من {{ count($fine) }}، تُمنح من محرّر الأدوار</small></div>
@foreach ([[$fOn, 'الممنوحة'], [$fOff, 'غير الممنوحة']] as $i => [$set, $t])
    @if ($set->count())
    <details class="ax-hid" @if (! $i) open @endif><summary>{{ $t }} ({{ $set->count() }})</summary>
        <ul class="ax-f">
        @foreach ($set as $f)
            <li class="{{ $f['granted'] ? 'on' : '' }}"><div><b>{{ $f['label'] }}</b> <span class="sub">في {{ $f['module_label'] }}</span>@if ($f['risky']) <small class="hot">حسّاسة</small>@endif<small>{{ $f['hint'] }} <bdi class="mono">{{ $f['key'] }}</bdi></small></div></li>
        @endforeach
        </ul></details>
    @endif
@endforeach
