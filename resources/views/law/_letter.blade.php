{{-- من ينتظر من في هذه المراسلة، وما رُدَّ به. $p من `LetterPage::of`، و$l المراسلة --}}
@php
    use App\Support\Platform\Counted;
    $link = fn (array $r) => new \Illuminate\Support\HtmlString('<a href="' . e($r['url']) . '">' . e($r['title']) . '</a>' . ($r['on'] ? ' <bdi>' . e($r['on']) . '</bdi>' : ''));
    $all = fn (array $some) => new \Illuminate\Support\HtmlString(implode('، ', array_map(fn ($r) => $link($r)->toHtml(), $some)));
@endphp
@if ($p['waits'] || $p['answer'] || $p['drafts'] || $p['about'])
<section class="sl-why" aria-labelledby="lw-next"><h3 id="lw-next">{{ $p['waits'] ? ($p['in'] ? 'تنتظر ردَّنا' : 'ننتظر ردَّ الجهة') : 'ما يتعلّق بها' }}</h3>
    @if ($p['dates'])@include('law._near', ['near' => $p['dates']])
    @elseif ($p['waits'] && $p['reads'])<p class="sub">لم يُكتب لها موعدُ ردّ. إن ذكره الكتابُ فاكتبه، وإن لم تطلب ردّاً فأغلقها.@if (hub_can(auth()->user(), 'letters', 'e')) <a href="{{ route('m.edit', ['letters', $l->id]) }}#f-replyBy">عدّلها</a>@endif</p>@endif
    @if ($p['answer'])<p>{{ $p['in'] ? 'رددنا عليها' : 'ردّت الجهةُ عليها' }}: {{ $link($p['answer']) }}@if ($p['late'])، بعد الموعد بـ{{ Counted::of($p['late'], 'day') }}@endif</p>@endif
    @if ($p['more'])<p>وتبعه: {{ $all($p['more']) }}</p>@endif
    @if ($p['drafts'])<p>ردٌّ لم يُرسل بعد: {{ $all($p['drafts']) }}</p>@endif
    @if ($p['about'])<p>هي ردٌّ على: {{ $all($p['about']) }}</p>@endif
    @if ($p['reply'] && ! $p['drafts'])<div class="wq-do"><a class="btn p" href="{{ route('m.create', ['letters'] + $p['reply']) }}">{{ $p['in'] ? 'اكتب ردَّنا' : 'سجّل ردَّ الجهة' }}</a></div>@endif</section>
@endif
