{{-- بطاقةُ اقتراحٍ واحد — تُستعمل في الصندوق وفي صفحة السجلّ. المتغيّرات: $p، $ev (الدليلُ بعين القارئ)، $title (اختياريّ)، $second (قرارٌ آخرُ يسبقه في الصفحة، اختياريّ) --}}
@php $act = \App\Support\Ai\Proposals\ProposalService::action($p->kind); @endphp
<article class="pp-swap">
    <header><span class="bdg i">🤖 اقتراح</span> <b>{{ \App\Support\Ai\Proposals\ProposalService::label($p->kind) }}</b>
        @if (! empty($title))<a href="{{ $act?->url($p) ?? route('m.show', [$p->module, $p->record_id]) }}">{{ $title }}</a>@endif
        <small>@if ($p->confidence !== null)ثقة {{ $p->confidence }}٪، @endif{{ $p->created_at?->diffForHumans() }}</small></header>
    @if ($act)
    <p class="pp-act"><b>{{ $act->summary($p) }}</b></p>
    @else
    {{-- قبل ← بعد --}}
    <div class="pp-ba"><div><span>الحاليّ</span><b>{{ $p->current_value !== '' && $p->current_value !== null ? $p->current_value : '—' }}</b></div>
        <i aria-hidden="true">←</i><div class="new"><span>المقترح</span><b>{{ $p->proposed_value }}</b></div></div>
    @endif
    @if ($p->rationale)<p class="pp-why">{{ \App\Support\Ai\Proposals\ProposalService::rationaleFor(auth()->user(), $p) }}</p>@endif
    @if (! empty($ev))
        <ul class="pp-ev">
            @foreach ($ev as $e)
                <li>@if ($e['quote'] !== null)«{{ $e['quote'] }}» — <a href="{{ $e['url'] }}">المصدر</a>@elseif ($e['url']) دليلٌ من حقلٍ محجوبٍ عن دورك — <a href="{{ $e['url'] }}">المصدر</a>@else دليلٌ من سجلٍّ لا تملك عرضه @endif</li>
            @endforeach
        </ul>
    @endif
    <footer>
        {{-- ما تُختار بنودُه يُعتمد من صفحته لا بنقرةٍ على الكلّ --}}
        @if ($pick = ! empty(\App\Support\Ai\Proposals\ProposalService::KINDS[$p->kind]['pick']))
        <a class="btn p" href="{{ $act->url($p) }}#followup">اقرأ البنود واختر</a>
        @else
        <form method="POST" action="{{ route('ai.proposals.apply', $p->id) }}">@csrf
            <button class="btn {{ ($second ?? false) ? '' : 'p' }}">✓ {{ ($second ?? false) ? 'افتح مهمة المتابعة' : 'اعتماد' }}</button>
        </form>
        @endif
        @if ($pick)
        @elseif ($act)
        @if ($act->url($p))<a class="btn ghost" href="{{ $act->url($p) }}#followup">راجع الأرقام وعدّل</a>@endif
        @else
        <details><summary class="btn ghost">✎ بقيمة معدّلة</summary>
            <form method="POST" action="{{ route('ai.proposals.apply', $p->id) }}">@csrf
                <input class="inp" name="value" value="{{ $p->proposed_value }}" aria-label="قيمةٌ معدّلة">
                <button class="btn sm">✎ اعتماد بقيمة معدّلة</button>
            </form></details>
        @endif
        <details><summary class="btn ghost">✗ رفض</summary>
            <form method="POST" action="{{ route('ai.proposals.reject', $p->id) }}">@csrf
                @if ($act)<label>سبب الرفض <input class="inp" name="reason" maxlength="290" required></label>@else<input class="inp" name="reason" aria-label="سبب الرفض (اختياريّ)" placeholder="سبب الرفض (اختياريّ)">@endif
                <button class="btn sm">✗ أكّد الرفض</button>
            </form></details>
    </footer>
</article>
