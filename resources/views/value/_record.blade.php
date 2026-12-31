{{-- أثرُ هذا السجل: ما يُقاس به، ورابطُ قياسه قبل أن يبدأ. يتوقع $row و$module --}}
@php $worth = \App\Support\Insights\Strategy\Worth\WorthBook::onRecord(auth()->user(), $module, $row); @endphp
@if ($worth && $worth['improvements'])<p class="sub">يُقاس أثرُه في: @foreach ($worth['improvements'] as $w)<a href="{{ $w['url'] }}">{{ $w['name'] }}</a> ({{ $w['stage'] }}){{ $loop->last ? '.' : '، ' }}@endforeach</p>@endif
@if ($worth && $worth['add'])<p class="sub"><a href="{{ $worth['add'] }}">{{ $worth['improvements'] ? 'قِس أثرَه بمقياسٍ آخر' : 'قِس أثرَه' }}</a> قبل أن يبدأ التنفيذ.</p>@endif
