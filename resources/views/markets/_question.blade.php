{{-- سؤالٌ وما كُتب عنه بمصدره. يتوقع $q و$m و$post و$writes و$mayTask --}}
@php
    $open = in_array(old('do'), ['fact', 'withdraw'], true) && old('question') === $q['key'];
    $mark = in_array($q['state'], ['old', 'differs'], true) ? $q['state_label'] : null;
    $live = array_merge([], ...array_column($q['lines'], 'facts'));
@endphp
<article class="sq" id="q-{{ $q['key'] }}"><p><b>{{ $q['ask'] }}</b> @if ($mark)<span class="bdg wn">{{ $mark }}</span>@endif</p>
    @if ($live)<ul class="wq-acted">@foreach ($q['lines'] as $l)@foreach ($l['facts'] as $f)
        <li><span>{{ $f['said'] }} @if ($f['kind'] === 'assumed')<span class="bdg wn">مفترض</span>@elseif ($l['state'] === 'old' && ! $mark)<span class="bdg wn">قدُم</span>@endif</span>
            <small>{{ ['source' => '', 'told' => 'قاله ', 'assumed' => 'على أساس: '][$f['kind']] }}@if ($f['url'])<a href="{{ $f['url'] }}" rel="noopener noreferrer nofollow" target="_blank">{{ $f['source'] }}</a>@else{{ $f['source'] }}@endif، <bdi>{{ $f['seen_on'] }}</bdi>. كتبه {{ $f['by'] }}</small></li>@endforeach @endforeach</ul>@endif
    @if ($q['before'])<details class="wq-more"><summary>ما كُتب قبله ({{ count($q['before']) }})</summary><ul class="wq-acted">@foreach ($q['before'] as $f)<li><span>{{ $f['said'] }}@if ($f['kind'] === 'assumed') <span class="bdg wn">مفترض</span>@endif</span><small>{{ $f['source'] }}، <bdi>{{ $f['seen_on'] }}</bdi></small></li>@endforeach</ul></details>@endif
    @if ($writes)<div class="wq-do"><details class="wq-more" @if ($open) open @endif><summary>{{ ['unknown' => 'أجب', 'differs' => 'احسم الخلاف'][$q['state']] ?? 'غيّر الجواب' }}</summary>
            @if ($live)<ul class="wq-acted">@foreach ($live as $f)<li><span>{{ $f['said'] }}</span><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="withdraw"><input type="hidden" name="market" value="{{ $m['id'] }}"><input type="hidden" name="question" value="{{ $q['key'] }}"><input type="hidden" name="fact" value="{{ $f['id'] }}">
                <label>ما الخطأ فيه؟<input class="inp" name="why" maxlength="300" required></label><button class="btn">اسحبه</button></form></li>@endforeach</ul>@endif
            @include('markets._answer')</details>
        @if ($mayTask && $q['state'] !== 'known')<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="task"><input type="hidden" name="market" value="{{ $m['id'] }}"><input type="hidden" name="question" value="{{ $q['key'] }}"><button class="btn ghost wq-more">افتح مهمة</button></form>@endif</div>@endif
</article>
