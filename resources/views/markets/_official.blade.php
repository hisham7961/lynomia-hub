{{-- إحصاءٌ رسميٌّ عن البلد (C-053): رقمٌ بسنته ومصدره ويوم قراءته. لا يُجيب وحدَه عن سؤالٍ من أسئلة السوق --}}
<section class="sl-src" id="official" aria-labelledby="mk-off"><h3 id="mk-off">أرقام رسمية{{ $o['country'] ? ' عن ' . $o['country'] : '' }}</h3>
<p class="sub">من {{ $o['source'] }}، عن البلد كله لا عن سوقنا فيه. تُعين من يكتب الجواب، ولا تجيب وحدها.</p>
@if ($o['rows'])<ul class="wq-acted">@foreach ($o['rows'] as $r)
    <li><span>{{ $r['label'] }}: @if ($r['said'] !== null)<b><bdi>{{ $r['said'] }}</bdi></b> في <bdi>{{ $r['year'] }}</bdi>@else<span class="wq-nil">{{ $r['note'] }}</span>@endif</span>
        <small>@if ($r['said'] !== null)@if ($r['note']){{ $r['note'] }} @endif قرأناه في <bdi>{{ $r['read_on'] }}</bdi>@if ($r['published_on'])، وحدّثه ناشره في <bdi>{{ $r['published_on'] }}</bdi>@endif. <a href="{{ $r['url'] }}" target="_blank" rel="noopener noreferrer">المصدر</a>@endif</small></li>@endforeach</ul>@endif
@if ($o['why_not'])<p class="sl-note">{{ $o['asked'] ? 'لا تُحدَّث الآن. ' : 'لا تُقرأ بعد. ' }}{{ $o['why_not'] }}</p>
@elseif (! $o['asked'])@if ($writes)<form method="POST" action="{{ $post }}" class="wq-do">@csrf<input type="hidden" name="do" value="official"><input type="hidden" name="market" value="{{ $m['id'] }}"><button class="btn">اقرأ أرقام {{ $o['country'] }}</button></form>@else<p class="wq-nil">لم يطلبها أحد بعد.</p>@endif
@endif</section>
