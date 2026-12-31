{{-- مصدرُ المهمّة التي فتحها مسارُ عملٍ أو معالجةُ نتيجة — لمن يملك فتحَ المصدر وحدَه --}}
@php $tkO = \App\Support\Workforce\TaskOrigin::of($row); @endphp
@if ($tkO)
    <p class="sub">فُتحت من: <a href="{{ hub_safe_url($tkO['url']) }}">{{ $tkO['label'] }}</a></p>
@endif
@includeWhen(! $wfPanel['first'], 'ai.workforce._task', ['w' => $wfPanel, 'follow' => collect()])
@include('value._record')
