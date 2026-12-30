{{-- وضعية الأمان: لوحةُ حُكم — المكسورُ بعلاجه أولاً، والتحذيرُ بعده، والسليمُ سطرٌ يُفتح --}}
@php $pg = collect($posture)->groupBy('tone'); @endphp
<section class="se-post" aria-labelledby="se-po">
    <header class="lead">
        <h3 id="se-po">وضعية الأمان</h3>
        <div class="se-score"><b>{{ $summary['score'] }}</b><span>٪ من الفحوص سليم</span></div>
        <div class="se-cells" aria-hidden="true">@foreach (['bad', 'wn', 'ok'] as $pt)@foreach ($pg[$pt] ?? [] as $c)<i class="{{ $pt }}"></i>@endforeach @endforeach</div>
        <ul><li class="bad"><b>{{ $summary['bad'] }}</b> مكسور</li><li class="wn"><b>{{ $summary['wn'] }}</b> تحذير</li><li class="ok"><b>{{ $summary['ok'] }}</b> سليم</li></ul>
    </header>
    <div class="se-fix">
        @foreach (['bad', 'wn'] as $pt)
            @foreach ($pg[$pt] ?? [] as $c)
                <article class="{{ $pt }}">
                    <h4><span class="vh">{{ $pt === 'bad' ? 'مكسور: ' : 'تحذير: ' }}</span>{{ $c['label'] }}@if ($c['value'] || $c['n'])<em>{{ $c['value'] ?: $c['n'] }}</em>@endif</h4>
                    <p>{{ $c['why'] }}</p>
                    @if ($c['fix'])<p class="se-do"><b>العلاج:</b> {{ $c['fix'] }}</p><a class="btn sm {{ $pt === 'bad' ? 'p' : '' }}" href="{{ $c['url'] }}">اذهب لإصلاحه ←</a>@endif
                </article>
            @endforeach
        @endforeach
        @if (! $summary['bad'] && ! $summary['wn'])<p class="se-calm">كلُّ الفحوص سليمة. لا شيء يحتاج إصلاحاً الآن.</p>@endif
    </div>
    @if (count($pg['ok'] ?? []))
        <div class="se-okl">
            @foreach ($pg['ok'] as $c)<details><summary>{{ $c['label'] }}@if ($c['value'] || $c['n']) <em>{{ $c['value'] ?: $c['n'] }}</em>@endif</summary><p>{{ $c['why'] }}</p></details>@endforeach
        </div>
    @endif
</section>
