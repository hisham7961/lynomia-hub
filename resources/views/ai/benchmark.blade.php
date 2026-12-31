@extends('layouts.app')
@section('title', 'قياس النماذج')
@section('content')
{{-- كلُّ نموذجٍ يُسأل الأسئلةَ نفسَها عن شركةٍ مصنوعة، والاقتراحُ يقبله المالكُ أو يتركه. المصدر: App\Support\Ai\Benchmark --}}
@php
    $counted = fn (int $n) => \App\Support\Platform\Counted::of($n, 'question');
    $usd = fn (int $micro) => \App\Support\Ai\Benchmark\Runs::say($micro);
    $open = $run !== null && in_array($run->state, \App\Models\AiBenchmarkRun::OPEN, true);
    $place = fn (string $id) => ! isset($ranks[$id]) ? 'ليس في السلسلة' : ($ranks[$id] === 0 ? 'الأول الآن' : 'احتياط ' . $ranks[$id]);
@endphp
<div class="tk-top"><h2>قياس النماذج</h2><p>{{ $counted(count($questions)) }} عن شركة مصنوعة، ولا يُرسل شيء من بيانات العمل</p></div>
@include('ai._sections')

@if ($run === null)
    <div class="empty"><b>لم يُقَس نموذج بعد.</b><div class="sub">{{ $owner ? 'اختر النماذج أدناه واكتب ميزانية القياس.' : 'يبدأ القياس مالك النظام وحده.' }}</div></div>
@else
<div class="us-top">
    <div class="us-cost"><b class="mono ltr">{{ \App\Support\Ai\Workforce\Money::usd($spent) }}</b> <span>دولار</span><p>أُنفق من ميزانية {{ $usd($run->budget_micro) }}</p></div>
    <div><b>{{ \App\Models\AiBenchmarkRun::STATES[$run->state] ?? $run->state }}</b><p>بدأ {{ $run->created_at?->diffForHumans() }}</p></div>
    <div><b>{{ $cases->where('state', '!=', 'waiting')->count() }} من {{ $cases->count() }}</b><p>سؤالاً انتهى، على {{ [1 => 'نموذج واحد', 2 => 'نموذجين'][count($tally)] ?? count($tally) . ' نماذج' }}</p></div>
    @php $failed = $cases->where('state', 'failed')->count(); @endphp
    <div class="{{ $failed ? 'wn' : '' }}"><b>{{ $failed }}</b><p>تعذّر لعطل حول النموذج، ولا يدخل في نتيجته</p></div>
</div>

@if ($open || $run->why)
<div class="wf-stop" role="status"><p>{{ $run->why ?? 'تُسأل النماذج على دفعات كل خمس دقائق، وتظهر النتائج هنا أولاً بأول.' }}</p>
    @if ($open && $owner)
    <div class="wf-do"><form method="POST" action="{{ route('ai.benchmark.raise', $run) }}">@csrf
        <input class="inp ltr" id="f-budget" name="budget" inputmode="decimal" required value="{{ old('budget') }}" aria-label="الميزانية الجديدة كلها بالدولار" placeholder="أعلى من {{ \App\Support\Ai\Workforce\Money::usd($run->budget_micro) }}"><button class="btn sm">ارفع الميزانية</button></form></div>
    <div class="wf-do"><form method="POST" action="{{ route('ai.benchmark.stop', $run) }}" data-confirm-native="إيقاف القياس؟ تبقى نتائج ما سُئل، ولا يُكمل بعدها.">@csrf<button class="btn ghost sm danger">أوقف القياس</button></form></div>
    @endif</div>
@endif

@if ($advice)
<section class="wf-wait" aria-labelledby="bm-h1">
    @if ($advice['better'])
        <h3 id="bm-h1">اقتراح: {{ $advice['better']->display_name }} أولاً في سلسلة «اسأل Hub» بدل {{ $advice['first']->display_name }}</h3>
        <ul>@foreach ($advice['why'] as $why)<li>{{ $why }}</li>@endforeach</ul>
        <p class="tk-hint">يبقى {{ $advice['first']->display_name }} احتياطاً بعده، ولا يتغير شيء قبل قبول المالك.</p>
        @if ($owner)<form class="wf-foot" method="POST" action="{{ route('ai.benchmark.accept', $run) }}">@csrf<input type="hidden" name="digest" value="{{ $advice['digest'] }}"><button class="btn p">اقبل الترتيب الجديد</button></form>@endif
    @else
        <h3 id="bm-h1">لا اقتراح</h3><p>{{ $advice['keeps'] }}</p>
    @endif
    @if ($advice['beside'])<p class="wf-foot">{{ $advice['beside'] }} نتيجته أفضل من الأول، وليس في السلسلة. <a href="{{ route('ai.profiles.index') }}">أضفه من التوجيه أولاً</a></p>@endif
</section>
@endif

<div class="ad-list" data-benchmark>
    @foreach ($tally as $id => $t)
    @php $pc = fn (int $n) => round($n * 100 / max(1, $t['of']), 1); $r = $t['right']; @endphp
    <article>
        <div><h3>{{ $t['model']?->display_name ?? 'نموذج محذوف' }}</h3><small>{{ $place($id) }}</small></div>
        <p>@if ($r['share'] === null)<small>لم يُسأل بعد</small>@else<b>{{ $r['share'] }}٪</b><small>± {{ $r['margin'] }}</small>@endif</p>
        <div class="ad-bal"><div aria-hidden="true"><i class="ok" style="--w:{{ $pc($r['passed']) }}%"></i><i class="no" style="--w:{{ $pc($r['of'] - $r['passed']) }}%"></i><i class="wait" style="--w:{{ $pc($t['failed']) }}%"></i></div>
            <small>{{ implode('، ', array_filter(['صحّ ' . $r['passed'] . ' من ' . $counted($r['of']), $t['failed'] ? 'وتعذّر ' . $t['failed'] : null, $t['waiting'] ? 'وبقي ' . $t['waiting'] : null])) }}</small>
            @if ($r['of'])<small>@foreach ($measures as $k => $label){{ $label }}: {{ $t['measures'][$k] }}{{ $loop->last ? '' : '، ' }}@endforeach</small>@endif</div>
        <p>@if ($t['cost'] !== null)<b>{{ \App\Support\Ai\Benchmark\Runs::perThousand($t['cost']) }}</b><small>لكل ألف سؤال، و{{ number_format($t['ms'] / 1000, 1) }} ث للسؤال</small>@endif</p>
    </article>
    @endforeach
</div>

<details class="tk-more"><summary>نتيجة كل سؤال</summary>
    <div class="tblwrap"><table class="tbl"><thead><tr><th>السؤال</th>@foreach ($tally as $t)<th>{{ $t['model']?->display_name ?? 'نموذج محذوف' }}</th>@endforeach</tr></thead><tbody>
    @foreach ($cases->groupBy('question') as $key => $of)
        <tr><td>{{ $questions[$key]['q'] ?? $key }}</td>
        @foreach ($tally as $id => $t)
            @php $c = $of->firstWhere('model_id', $id); @endphp
            <td><div>@if ($c === null || $c->state === 'waiting')لم يُسأل بعد
                @elseif ($c->state === 'failed')<span class="bdg wn">تعذّر</span> {{ \App\Support\Ai\Benchmark\Runs::failure((string) $c->failure) }}
                @elseif ($c->passed)<span class="bdg ok">صحّ</span>
                @else<span class="bdg bad">لم يصحّ</span> {{ $c->failure ? \App\Support\Ai\Benchmark\Runs::failure($c->failure) : implode('، ', \App\Support\Ai\Benchmark\Score::missed($c->verdict ?? [])) }}@endif</div></td>
        @endforeach</tr>
    @endforeach
    </tbody></table></div></details>
@endif

@if ($offer)
<section class="ai-form" aria-labelledby="bm-h2"><h3 id="bm-h2">قياس جديد</h3>
    <div class="wf-role"><form method="POST" action="{{ route('ai.benchmark.store') }}">@csrf
        <fieldset class="wf-set" id="f-models"><legend>النماذج، أربعة على الأكثر</legend>
            @foreach ($offer as $id => $o)<label><input type="checkbox" name="models[]" value="{{ $id }}" @checked(in_array($id, (array) old('models', []), true)) @disabled($o['why'] !== null)> {{ $o['model']->display_name }}
                <small>{{ $o['model']->provider->label }}، {{ $place($id) }}. {{ $o['why'] ?? 'تقدير الأسئلة كلها ' . $usd($o['cost'] * count($questions)) }}</small></label>@endforeach
        </fieldset>
        <div class="row"><label for="f-budget">الميزانية كلها (دولار)<input class="inp ltr" id="f-budget" name="budget" inputmode="decimal" required placeholder="0.50" value="{{ old('budget') }}"></label></div>
        <p class="tk-hint">تُسأل الميزانية قبل كل نداء. إن لم تكفِ السؤال التالي وقف القياس، ويُكمل من حيث وقف إن رفعتها.</p>
        <div class="wf-foot"><button class="btn p">ابدأ القياس</button></div></form></div></section>
@elseif ($owner && $run === null)
    <p class="tk-hint">لا نموذج مفعّلاً يُقاس. <a href="{{ route('ai.models.all') }}">فعّل نموذجاً</a> أولاً.</p>
@endif

@if ($runs->count() > 1)
<section class="ai-form" aria-labelledby="bm-h3"><h3 id="bm-h3">آخر القياسات</h3>
    <ul class="wf-runs">@foreach ($runs as $r)<li><a href="{{ route('ai.benchmark', $loop->first ? [] : ['run' => $r->id]) }}" @if ($r->is($run)) aria-current="page" @endif>{{ $r->created_at?->diffForHumans() }}</a><span>{{ $r->why }}</span><span class="bdg">{{ \App\Models\AiBenchmarkRun::STATES[$r->state] ?? $r->state }}</span></li>@endforeach</ul></section>
@endif

<details class="tk-more"><summary>كيف يُقاس؟</summary>
    <p>يمر السؤال بـ«اسأل Hub» نفسه: تعليماته وأدواته وفحص مراجعه وأرقامه. لكن الأدوات تقرأ من شركة مصنوعة بدل السجلات.</p>
    <p>يصحّ الجواب إن أصاب المطلوب، وبقيت أرقامه كلها بعد الفحص، وذكر مصدره، وكُتب بالعربية. ويُحسب ذلك ولا يُسأل عنه نموذج آخر. والبدء بالقراءة المناسبة يُعرض ولا يُسقط الجواب.</p>
    <p>الرقم بعد ± هو ما قد يكون صدفة في عدد كهذا من الأسئلة. ولا يُقترح تغيير إلا على {{ $counted(\App\Support\Ai\Benchmark\Advice::LEAST) }} مشتركاً فأكثر.</p>
    <p>نص الأجوبة لا يُحفظ. والكلفة من دفتر الاستهلاك، وتُحسب على ميزانيات الذكاء كغيرها.</p></details>
@endsection
