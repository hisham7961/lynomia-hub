{{-- ما يقوله أصلٌ واحدٌ عن الشيء. $p من `Sides::of` --}}
<div class="rv-part">
    <small>{{ $p['where'] }}</small>
    @if ($p['hidden'] !== null)<b class="nil">{{ $p['hidden'] }}</b>
    @else
        <b><bdi>{{ $p['name'] ?? 'لم يعد عند مصدره' }}</bdi></b>
        @if ($p['name'] !== null && ! $p['there'])<span class="bdg wn">لم يعد عند مصدره</span>@endif
        @if ($p['note'] ?? null)<em>{{ $p['note'] }}</em>@endif
        @if ($p['values'])<dl>@foreach ($p['values'] as $v)<div><dt>{{ $v['label'] }}</dt><dd><bdi>{{ $v['value'] }}</bdi></dd></div>@endforeach</dl>@endif
        @if ($p['source'] !== null && $p['dataset'] !== null && $p['key'] !== null)<a href="{{ route('sourcereview.record', ['dataset' => $p['dataset'], 'source' => $p['source'], 'key' => $p['key']]) }}">تاريخ هذا السجل</a>@endif
    @endif
</div>
