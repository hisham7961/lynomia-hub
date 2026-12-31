{{-- أوزانُ ترتيب الفرص: نسخٌ يقترحها شخصٌ ويعتمدها آخر --}}
@php
    use App\Support\Insights\Decisions\Weights; use App\Support\Insights\Strategy\{ChanceScore, PlanStanding};
    $by = Weights::inForce(ChanceScore::MODEL); $wt = Weights::waiting(ChanceScore::MODEL); $say = fn ($w) => collect($w)->map(fn ($v, $k) => ChanceScore::LABELS[$k] . ' ' . PlanStanding::plain($v))->implode('، ');
@endphp
<details class="tk-more" @if ($wt || $errors->has('weights')) open @endif><summary>كيف تُرتَّب الفرص؟ (أوزان النسخة {{ $by['version'] }})</summary>
    <p>لكلِّ فرصةٍ درجةٌ من 100: {{ $say($by['weights']) }}. ما لم يُكتب لا يُحسب صفراً. وإن كان المعروفُ أقلَّ من {{ PlanStanding::plain($by['least']) }} من مئة فلا درجة، ويُقال ما الناقص.</p>
    @if ($wt)<p>أوزانٌ مقترحة تنتظر الاعتماد: {{ $say(Weights::ordered($wt->weights, ChanceScore::MODEL)) }}. السبب: {{ $wt->why }}</p>
        @if (Weights::mayDecide(auth()->user(), $wt))@if ($wtNo = Weights::whyNotApprove(auth()->user(), $wt))<p>{{ $wtNo }}</p>@endif<div class="wq-do">@foreach (array_diff_key(['approve' => 'اعتمد الأوزان', 'refuse' => 'ارفضها'], $wtNo ? ['approve' => 1] : []) as $k => $l)<form method="POST" action="{{ route('opportunities.weights') }}">@csrf<input type="hidden" name="id" value="{{ $wt->id }}"><input type="hidden" name="do" value="{{ $k }}"><button class="btn {{ $k === 'approve' ? 'p' : 'ghost' }}">{{ $l }}</button></form>@endforeach</div>
        @else<p>يعتمدها شخصٌ غير الذي اقترحها، ومعه راية الاعتماد.</p>@endif
    @elseif (Weights::mayPropose(auth()->user(), ChanceScore::MODEL))
        <form method="POST" action="{{ route('opportunities.weights') }}" class="wq-invite">@csrf
            @foreach (ChanceScore::LABELS as $k => $l)<label>{{ $l }}<input class="inp mono" name="weights[{{ $k }}]" inputmode="decimal" value="{{ old('weights.' . $k, PlanStanding::plain($by['weights'][$k])) }}" required></label>@endforeach
            <label class="wide">لماذا نغيّرها؟<textarea class="inp" name="why" rows="2" maxlength="1000" required>{{ old('why') }}</textarea></label><button class="btn">اقترح الأوزان</button></form>
    @endif</details>
