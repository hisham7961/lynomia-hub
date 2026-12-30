{{-- مجموعةٌ في بطاقة، وكلُّ وحدةٍ بأربع خاناتٍ تُضاء بما يُمنح فعلاً --}}
@php $axO = ['v' => ['عرض', 'sky'], 'a' => ['إضافة', 'teal'], 'e' => ['تعديل', 'amber'], 'd' => ['حذف', 'coral']]; $axS = ['v' => 'عر', 'a' => 'إض', 'e' => 'تع', 'd' => 'حذ']; @endphp
<div class="ax-m">
@foreach ($matrix as $gLabel => $g)
    @php // سببٌ واحدٌ لكل المحجوب في المجموعة يُقال مرّةً في رأسها
        $axR = collect($g['rows'])->where('v', false)->pluck('reason')->filter()->unique(); $axOne = ($why ?? true) && $axR->count() === 1 && collect($g['rows'])->where('v', false)->count() > 1; @endphp
    <section class="ax-g">
        <h4><span aria-hidden="true">{{ $g['icon'] }}</span>{{ $gLabel }}<small>{{ collect($g['rows'])->where('v', true)->count() }} من {{ count($g['rows']) }}</small></h4>
        @if ($axOne)<p>{{ $axR->first() }}</p>@endif
        <ul>
        @foreach ($g['rows'] as $row)
            <li class="{{ $row['v'] ? '' : 'no' }}"><b title="{{ $row['key'] }}">{{ $row['label'] }}</b>
                <span class="ax-c" role="img" aria-label="{{ implode('، ', array_map(fn ($o) => $axO[$o][0] . ($row[$o] ? ' مسموح' : ' ممنوع'), array_keys($axO))) }}">@foreach ($axO as $o => [$ol, $oh])<i class="{{ 'h-' . $oh }} {{ $row[$o] ? 'on' : '' }}" title="{{ $ol }}">{{ $axS[$o] }}</i>@endforeach</span>
                @if (! $row['v'] && ($why ?? true) && ! $axOne && ! empty($row['reason']))<small>{{ $row['reason'] }}</small>@endif</li>
        @endforeach
        </ul>
    </section>
@endforeach
</div>
