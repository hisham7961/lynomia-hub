{{-- المكاتبُ ومسؤولوها (E-002): إيقافٌ لمن يُسأل عنها، وفتحٌ وتعديلٌ لمن يدير. المتغيّرات: $offices، $companies، $heads، $company --}}
@if ($offices || ($companies && $heads))
<section class="ai-form" aria-labelledby="wf-h3"><h3 id="wf-h3">المكاتب</h3>
    @foreach ($offices as $o)
    <div class="wf-role"><p><b>{{ $o['name'] }}</b> {{ $o['company']['name'] }}. المسؤول {{ $o['responsible']['name'] ?: 'غير معروف' }}، {{ $o['employees'] === 0 ? 'لا أحد فيه' : \App\Support\Platform\Counted::of($o['employees'], 'digital') }}@if ($o['about']). {{ $o['about'] }}@endif @if ($o['needs_review'])<span class="bdg i">مراجعة مستقلة قبل القبول</span>@endif</p>
        @if ($o['not_working'])<p class="wf-warn">⚠️ لا يعمل من في هذا المكتب: {{ $o['not_working'] }}</p>@endif
        <div class="wf-wide">@if ($o['can']['stop'])@include('ai.workforce._stop', ['scope' => 'office', 'id' => $o['id'], 'label' => 'إيقاف المكتب'])@endif
            @if ($o['can']['manage'])<details class="wf-do"><summary class="btn ghost sm">عدّله</summary><form method="POST" action="{{ route('ai.workforce.offices.change', $o['id']) }}">@csrf
                <input class="inp" name="name" required maxlength="80" aria-label="اسم المكتب" value="{{ $o['name'] }}"><input class="inp" name="about" maxlength="300" aria-label="عمل المكتب" placeholder="عمل المكتب (اختياري)" value="{{ $o['about'] }}">
                <select class="inp" name="responsible" required aria-label="مسؤول المكتب">@if (! isset($heads[$o['company']['id']][$o['responsible']['id']]))<option value="">اختر المسؤول</option>@endif @foreach ($heads[$o['company']['id']] ?? [] as $id => $n)<option value="{{ $id }}" @selected($id === $o['responsible']['id'])>{{ $n }}</option>@endforeach</select>
                @if (\App\Support\Ai\Workforce\Reviews::ready())<label class="wf-when"><input type="checkbox" name="needs_review" value="1" @checked($o['needs_review'])> لا تُقبل مسوداته قبل مراجعة مستقلة</label>@endif<button class="btn sm">احفظ</button></form></details>
            @if ($o['employees'] === 0)<details class="wf-do"><summary class="btn ghost sm danger">أغلقه</summary><form method="POST" action="{{ route('ai.workforce.offices.close', $o['id']) }}">@csrf<input class="inp" name="why" required maxlength="300" aria-label="سبب الإغلاق" placeholder="سبب الإغلاق"><button class="btn sm danger">أغلق المكتب</button></form></details>@endif @endif</div></div>
    @endforeach
    @if ($companies && $heads)
    <details class="wf-role"><summary><b>مكتب جديد</b> <span>مسؤوله يرى عمل من فيه وكلفتهم ويوقفهم</span></summary>
        @foreach ($companies as $cid => $cn)<form method="POST" action="{{ route('ai.workforce.offices.open') }}">@csrf<input type="hidden" name="company" value="{{ $cid }}">
            <div class="row"><label>اسم المكتب في {{ $cn }}<input class="inp" name="name" required maxlength="80"></label>
                <label>المسؤول<select class="inp" name="responsible" required><option value="">اختر</option>@foreach ($heads[$cid] ?? [] as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></label>
                <label>عمله (اختياري)<input class="inp" name="about" maxlength="300"></label></div><div><button class="btn">افتح المكتب</button></div></form>@endforeach</details>
    @endif
</section>
@endif
