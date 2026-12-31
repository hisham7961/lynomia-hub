{{-- ما كُتب في الملفّ، والأحدثُ أولاً. من `EntityPage::log` --}}
<section class="sl-src"><h3>ما كُتب فيه</h3>
    @if (! $log)<p class="wq-nil">لم يُكتب شيءٌ بعد.</p>
    @else<ul class="lw-l">@foreach ($log as $x)<li class="lw-f"><div><b>{{ $x['what'] }}</b><small><bdi>{{ $x['text'] }}</bdi></small>@if ($x['note'])<small>{{ $x['closed_by'] ? $x['closed_by'] . ': ' : '' }}{{ $x['note'] }}</small>@endif</div>
        <small><span class="bdg g">{{ $x['state'] }}</span> @if ($x['from'])من <bdi>{{ $x['from'] }}</bdi>@if ($x['to']) إلى <bdi>{{ $x['to'] }}</bdi>@endif، @endif{{ $x['by'] ? 'كتبه ' . $x['by'] . ' ' : '' }}<bdi>{{ $x['at']?->format('Y-m-d') }}</bdi>@if ($x['verified_by'])، تحقّق منه {{ $x['verified_by'] }}@endif</small></li>@endforeach</ul>@endif</section>
