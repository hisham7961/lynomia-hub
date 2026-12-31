{{-- عمرُ الطلب: كيف أُغلق، وسحبُه، واسترجاعُ قراره، وسيرتُه. يتوقّع $row و$pending و$gone من `approval_exec` --}}
@php
    $alMe    = auth()->user();
    $alMine  = \App\Support\Platform\TwoPeople::isOwn($alMe, $row);
    $alWhy   = \App\Support\Platform\Approvals\ApprovalLife::whyNotTakenBack($row, $alMe);
    $alTrail = \App\Support\Platform\Approvals\ApprovalEvents::trail($row, $alMe);
@endphp
@if ($gone)
    <p class="sub">{{ \App\Support\Platform\Approvals\ApprovalWords::of('expired') }}</p>
@elseif ($row->closed_as && ! $apHid('status'))
    <p class="sub">أُغلق بلا قرار{{ $row->closed_at ? ' في ' . $row->closed_at->format('Y-m-d H:i') : '' }}.@if (filled($row->closed_note)) <b>السبب:</b> {{ $row->closed_note }}@endif
        @if ($row->superseded_by)<a class="lnk" href="{{ route('m.show', ['approvals', $row->superseded_by]) }}">افتح الطلب الأحدث</a>@endif</p>
@elseif ($row->decided_digest && $row->decided_digest !== \App\Support\Platform\Approvals\ApprovalContent::digest($row))
    <p class="sub"><b>تغيّر محتوى هذا الطلب بعد قراره</b>، في بياناته أو مرفقاته. القرارُ على ما كان قبل التغيير.</p>
@endif
@if ($pending && $alMine && ! $gone)
    <form method="POST" action="{{ route('approvals.withdraw', $row->id) }}" data-confirm="سحب الطلب؟ لن يُحسم ولن يُنفَّذ." style="margin-top:14px">
        @csrf<button class="btn ghost sm" type="submit">سحب الطلب</button>
    </form>
@elseif ($alWhy === null)
    {{-- المعلّقُ لا يُسترجع منه إلا آخرُ موافقةٍ في سلسلةٍ متتابعة، ما لم يوافق من بعدها --}}
    <details style="margin-top:14px"><summary>{{ $pending ? 'استرجاع آخر موافقة' : 'استرجاع القرار' }}</summary>
        <form method="POST" action="{{ route('approvals.takeback', $row->id) }}" class="apno" style="margin-top:8px" data-confirm="{{ $pending ? 'استرجاع آخر موافقة؟ يعود الدورُ إلى صاحب خطوتها.' : 'استرجاع القرار؟ يعود الطلب إلى الانتظار ويُبلَّغ صاحبُه.' }}">
            @csrf<input class="inp" name="reason" required minlength="3" maxlength="500" placeholder="سبب الاسترجاع" aria-label="سبب الاسترجاع">
            <button class="btn" type="submit">{{ $pending ? 'استرجاع الموافقة' : 'استرجاع القرار' }}</button>
        </form>
    </details>
@elseif ((string) $row->decided_by === (string) $alMe->id && in_array($alWhy, ['was_executed', 'decided_before', 'signed', 'papers_after'], true))
    <p class="sub" style="margin-top:14px">{{ \App\Support\Platform\Approvals\ApprovalWords::of($alWhy) }}</p>
@endif
@if (count($alTrail) > 1 && ! $apHid('status'))
    <details style="margin-top:14px"><summary>سيرة الطلب</summary>
        @foreach ($alTrail as $ev)
            <div class="vrow"><time class="mono sub" datetime="{{ $ev['at'] }}">{{ \Illuminate\Support\Carbon::parse($ev['at'])->format('Y-m-d H:i') }}</time>
                <span><b>{{ $ev['label'] }}</b>@if ($ev['by']) {{ $ev['by'] }}@endif @if (filled($ev['note']))<span class="sub"> {{ \Illuminate\Support\Str::limit($ev['note'], 220) }}</span>@endif</span></div>
        @endforeach
    </details>
@endif
