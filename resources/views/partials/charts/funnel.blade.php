{{-- كم بلغ كلَّ خطوة (`Charts\Funnel`). كلُّ خطوةٍ اسمُها وعددُها وما مضى إليها ممّا قبلها نصّاً، والعمودُ للعين. $id · $question · $steps · $money(خريطةُ المبالغ) --}}
<section class="ch-funnel" aria-labelledby="{{ $id }}"><h3 id="{{ $id }}">{{ $question }}</h3>
    <ol>@foreach ($steps as $s)<li><p><span>{{ $s['name'] }}</span> <b>{{ $s['value'] ?? 'غير معلوم' }}</b>@if ($s['onward'] !== null) <small>{{ $s['onward'] }}٪ ممّا قبلها</small>@endif</p>
        <span class="rail" aria-hidden="true">@if ($s['width'] === null)<i class="none"></i>@elseif ($s['width'] > 0)<i style="--w:{{ $s['width'] }}%"></i>@endif</span>
        <small class="mono">{{ $money($s['money']) }}</small></li>@endforeach</ol>
</section>
