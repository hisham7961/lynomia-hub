{{-- موقعٌ واحد. يتوقع $s (من PresenceBook::sites) و$post و$company وحقوقَ القارئ --}}
@php
    $c = $s['cert']; $bad = in_array('down', $s['issues'], true);
    // ما لا يُنتظر منه جوابٌ (قيد التطوير، متوقف) يكفيه حالُه المكتوب
    $tag = match (true) { $bad => ['bad', 'لا يُجيب'], $s['state'] === 'up' => ['ok', 'يُجيب'], $s['state'] === 'shaky' => ['wn', 'تعثّر'], ! $s['works'] => null, default => ['wn', 'لا نعرف'] };
@endphp
<details class="sl-table" id="s-{{ $s['id'] }}" @if ($s['issues']) open @endif><summary>{{ $s['name'] }}@if (! $s['works'] && $s['status'])، {{ $s['status'] }}@endif @if ($tag)<span class="bdg {{ $tag[0] === 'ok' ? 'ok' : ($tag[0] === 'bad' ? 'bad' : 'wn') }}">{{ $tag[1] }}</span>@endif <small class="sub"><bdi>{{ $s['host'] }}</bdi></small></summary>
    <p class="sub">{{ $s['said'] }}</p>
    <dl>
        @if ($s['percent'] !== null)<div><dt>في ثلاثين يوماً</dt><dd>أجاب {{ $s['percent'] }}٪ من {{ \App\Support\Platform\Counted::of($s['checks'], 'check') }}@if ($s['checked_since'] > now()->subDays(29)->toDateString()) منذ <bdi>{{ $s['checked_since'] }}</bdi>@endif.@if ($s['downs']) توقّف {{ \App\Support\Platform\Counted::of($s['downs'], 'time') }} في تسعين يوماً، وعاد آخرَ مرةٍ في <bdi>{{ $s['down_last'] }}</bdi>.@endif</dd></div>@endif
        <div><dt>الشهادة</dt><dd>{{ $c === null ? 'لا نعرف نهايتَها.' : $c['said'] }}@if ($c && $c['differs'])<br>{{ $c['typed'] ? "المكتوبُ في السجل: {$c['typed']}." : 'لم تُكتب في السجل.' }}@endif</dd></div>
        @if ($s['domains_seen'])<div><dt>النطاق</dt><dd>{{ $s['domain']['said'] ?? 'لا تاريخَ مسجلاً لانتهائه.' }}</dd></div>@endif
        <div><dt>آخرُ تدقيقٍ تقني</dt><dd>{{ $s['audit'] ?? 'لم يُسجَّل.' }}</dd></div>
    </dl>
    <div class="wq-do">
        @if ($s['state'] === 'unwatched' && $mayWatch)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="watch"><input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="site" value="{{ $s['id'] }}"><button class="btn p">راقبه</button></form>@endif
        @if ($s['state'] !== 'unwatched' && $mayCheck)<form method="POST" action="{{ route('monitor.check', ['websites', $s['id']]) }}">@csrf<button class="btn">افحصه الآن</button></form>@endif
        @if ($c && $c['differs'] && $mayCert)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="cert"><input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="site" value="{{ $s['id'] }}"><input type="hidden" name="seen" value="{{ $c['to'] }}"><button class="btn">اكتب {{ $c['to'] }} في السجل</button></form>@endif
        @if ($s['issues'] && $mayTask)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="task"><input type="hidden" name="company" value="{{ $company }}"><input type="hidden" name="site" value="{{ $s['id'] }}"><button class="btn">افتح مهمة</button></form>@endif
        <a class="btn ghost" href="{{ route('m.show', ['websites', $s['id']]) }}">سجلُّه</a>
        @if ($s['url'])<a class="btn ghost" href="{{ $s['url'] }}" target="_blank" rel="noopener noreferrer">افتح الموقع</a>@endif
    </div>
</details>
