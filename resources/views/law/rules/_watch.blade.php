{{-- ما ينتظر من ينظر في صفحة مصدر، وما عُلّم من أسطرها أنه يتغيّر كلَّ مرّة. $x المصدر، $w متابعتُه --}}
@php use App\Support\Law\Sources\SourceMarks; use App\Support\Platform\Counted; @endphp
@if ($w->state === 'on' && $w->doubt !== null)
    <details class="wq-more" open><summary>أهذا هو النصّ؟</summary>
        @if ($w->landed)<small>قُرئ من <span dir="ltr">{{ $w->landed }}</span></small>@endif
        <p class="wq-nil">في ما قُرئ {{ Counted::of(substr_count($w->doubt, "\n") + 1, 'line') }}، وهذا أوّلُه:</p>
        @foreach (SourceMarks::glance($w) as $line)<p class="wq-say">{{ $line }}</p>@endforeach
        @if ($writes)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="accept"><input type="hidden" name="source" value="{{ $x->id }}"><input type="hidden" name="seen" value="{{ SourceMarks::print($w) }}"><button class="btn sm">نعم، هذا هو النصّ</button></form>
        <p class="wq-nil">وإن لم يكن هو، فصحّح عنوانَ المصدر أو أوقف متابعتَه.</p>@endif</details>
@endif
@if (($w->skips ?? []) !== [])
    <details class="wq-more"><summary>لا يُنبَّه بتغيُّر {{ Counted::of(count($w->skips), 'line') }}</summary>
        @foreach ($w->skips as $one)<div class="wq-say">{{ $one['line'] }}<small>علّمه {{ $done[$one['by']] ?? 'حسابٌ محذوف' }} في <bdi>{{ $one['on'] }}</bdi></small>
            @if ($writes)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="unskip"><input type="hidden" name="source" value="{{ $x->id }}"><input type="hidden" name="mark" value="{{ $one['id'] }}"><button class="btn sm ghost">نبّه بتغيُّره</button></form>@endif</div>@endforeach</details>
@endif
@if ($moved !== [])
    <details class="wq-more"><summary>ما تبدّل في أسطرٍ لا يُنبَّه بها</summary>
        @foreach ($moved as $t)<div class="wq-say"><small>في <bdi>{{ $t->seen_at->toDateString() }}</bdi>@if ($t->rules)، وقد يمسّ {{ Counted::of(count($t->rules), 'rule') }}@endif</small> كان: {{ $t->was }}<br>وصار: {{ $t->now }}</div>@endforeach</details>
@endif
