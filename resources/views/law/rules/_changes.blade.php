{{-- ما رُصد من تغيُّرٍ في النصوص: الفرقُ، والقواعدُ التي تستند إليه، ومن نظر فيه --}}
@php use App\Models\LawSourceChange; use App\Support\Law\Sources\{LawText, SourceMarks}; use App\Support\Platform\Counted; @endphp
<section class="sl-src lw-c" id="changes"><h3>ما تغيّر في النصوص</h3><ul class="lw-l">
@foreach ($changes as $c)
    @php $src = $sources->firstWhere('id', $c->source_id); $rules = collect($c->rules ?? [])->map(fn ($id) => $hit[$id] ?? null)->filter(); $watch = $watches[$c->source_id] ?? null; $marked = array_column($watch?->skips ?? [], 'shape'); @endphp
    <li class="lw-f" id="c-{{ $c->id }}"><div><b>{{ $src?->title }}</b>
        <small>{{ LawSourceChange::KINDS[$c->kind] ?? '' }}. رُصد في <bdi>{{ $c->seen_at->toDateString() }}</bdi>@if ($c->since)، وآخرُ قراءةٍ قبله في <bdi>{{ $c->since->toDateString() }}</bdi>@endif</small>
        @if ($c->removed_count || $c->added_count)<details class="wq-more" @if (! $c->done_at) open @endif><summary>{{ implode('، و', array_filter([$c->removed_count ? 'ذهب ' . Counted::of($c->removed_count, 'line') : null, $c->added_count ? 'جدّ ' . Counted::of($c->added_count, 'line') : null])) }}</summary>
            @foreach (['ذهب' => [$c->removed ?? [], $c->removed_count], 'جدّ' => [$c->added ?? [], $c->added_count]] as $word => [$lines, $all])
                @if ($lines !== [])<h4>{{ $word }}</h4>@foreach ($lines as $at => [$no, $line])<div class="wq-say"><small>سطر {{ $no }}</small> {{ $line }}
                    @if ($writes && $word === 'جدّ' && ($watch?->state === 'on') && ! str_ends_with($line, '…') && ($shape = LawText::shape($line)) !== null && ! in_array($shape, $marked, true))@if (($citing[$c->source_id] ?? 0) > 0)<small>{{ SourceMarks::warning($citing[$c->source_id]) }}</small>@endif<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="skip"><input type="hidden" name="change" value="{{ $c->id }}"><input type="hidden" name="at" value="{{ $at }}"><button class="btn sm ghost">يتغيّر كلَّ مرّة، لا تنبّه به</button></form>@endif</div>@endforeach
                @if ($all > count($lines))<p class="wq-nil">حُفظ منها {{ Counted::of(count($lines), 'line') }} من {{ $all }}. افتح الصفحةَ لتقرأ الباقي.</p>@endif @endif
            @endforeach</details>@endif
        @if ($rules->isEmpty())<small>لم تستند إليه قاعدةٌ معتمدةٌ ساعتَها.</small>@else<small>قواعدُ معتمدةٌ تستند إليه، وبقيت كما هي:</small>@foreach ($rules as $v)<small><a href="{{ route('law.rules.version', $v->id) }}">{{ $v->title ?: $v->rule?->ref() }}</a>{{ $v->state !== 'active' ? '، لم تعد سارية' : ($v->review_at ? '، تحتاج نظراً' : '، نُظر فيها') }}</small>@endforeach @endif
        @if ($drafts && ! $c->done_at && ($c->removed || $c->added))<form method="POST" action="{{ route('law.rules.draft') }}">@csrf<input type="hidden" name="do" value="change"><input type="hidden" name="change" value="{{ $c->id }}"><button class="btn sm ghost">صف ما تغيّر بالذكاء</button></form>@endif
        @if ($closes && ! $c->done_at)<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="changed"><input type="hidden" name="change" value="{{ $c->id }}"><label class="wide">ما وجدتَه في التغيُّر<input class="inp" name="note" maxlength="500" value="{{ old('change') === $c->id ? old('note') : '' }}" required></label><button class="btn sm">نظرتُ فيه</button></form>@endif</div>
        @if ($c->done_at)<small>نظر فيه {{ $done[$c->done_by] ?? 'حسابٌ محذوف' }} في <bdi>{{ $c->done_at->toDateString() }}</bdi>: {{ $c->done_note }}</small>
        @else<small>لم يُنظر فيه بعد.</small>@endif</li>
@endforeach
</ul></section>
