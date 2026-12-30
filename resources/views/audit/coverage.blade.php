@extends('layouts.app')
@section('title', 'محلّل تغطية التدقيق')
@section('content')
@include('partials.pagehead', ['icon' => '🧭', 'title' => 'محلّل تغطية التدقيق', 'crumb' => 'النظام',
    'sub' => 'هل ثمّة عملياتٌ مهمّة بلا تدقيق؟ — سجلُّ الوحدات × سمة Auditable × الكتالوج الأمنيّ × مواضعُ الكتابة الفعلية'])

{{-- (WP-5.5 · §1.7) القاعدةُ الصارمة: لا يقينَ مزيَّفاً — المسحُ النصّيّ يُثبت
     وجودَ موضعِ كتابةٍ حرفيّ ولا يُثبت تنفيذَه، فما لا يُثبَت يُقال «يحتاج مراجعة» --}}
<div class="au-seal">
    <div class="kpi">
        <div class="lbl">📦 وحداتٌ مغطّاة CRUD</div>
        <div class="val">{{ $report['modules']['audited'] }}/{{ $report['modules']['total'] }}</div>
        <div class="sub">سمةُ Auditable تكتب الإضافة والتعديل والحذف آلياً</div>
    </div>
    <div class="kpi">
        <div class="lbl">✅ صيغٌ مثبَتة حرفياً</div>
        <div class="val">{{ $report['counts']['proven'] }}</div>
        <div class="sub">موضعُ كتابةٍ حرفيّ وُجد في app/</div>
    </div>
    <div class="kpi">
        <div class="lbl">🧬 صيغٌ مشتقّة بنيوياً</div>
        <div class="val">{{ $report['counts']['derived'] }}</div>
        <div class="sub">سمةُ وحدةٍ أو كاتبٌ آخر — إثباتُ بنيةٍ لا صيغة</div>
    </div>
    <div class="kpi {{ $report['counts']['review'] > 0 ? 'wn' : '' }}">
        <div class="lbl">🔍 يحتاج مراجعة</div>
        <div class="val">{{ $report['counts']['review'] }}</div>
        <div class="sub">لا إثباتَ نصّياً — تُراجَع بعينٍ بشرية لا تُدّعى</div>
    </div>
</div>

@if (count($report['modules']['missing']))
    <div class="se-warn">
        <b>⚠️ وحداتٌ بلا سمة Auditable — CRUD فيها بلا أثر:</b>
        <div class="sub">{{ implode('، ', $report['modules']['missing']) }}</div>
    </div>
@endif

{{-- الثغراتُ المعلومة — حالُها يُفحص من المصدر لا يُفترض: إغلاقُها لاحقاً يقلبها هنا بلا تحرير --}}
<section class="se-sec"><header><h3>الثغراتُ المعروفة</h3></header>
    <ul class="au-gaps">
        @foreach ($report['gaps'] as $g)
            <li class="{{ ['closed' => 'ok', 'partial' => 'wn', 'open' => 'bad'][$g['state']] ?? '' }}"><i aria-hidden="true"></i><em>{{ ['closed' => 'مغلقة', 'partial' => 'جزئية', 'open' => 'مفتوحة'][$g['state']] ?? $g['state'] }}</em><b>{{ $g['title'] }}</b><p>{{ $g['note'] }}</p></li>
        @endforeach
    </ul></section>

{{-- خريطةُ الكتالوج الأمنيّ: كلُّ كودٍ خليّةٌ لونُها درجةُ إثباته، ويُفتح دليلُها. ما يحتاج عيناً أولاً --}}
<section class="se-sec"><header><h3>خريطة التغطية</h3><p class="au-key"><span class="wn">يحتاج مراجعة</span><span>مشتق</span><span class="ok">مغطّى</span></p></header>
    <ul class="au-map">
        @forelse (collect($report['events'])->sortBy(fn ($e) => ['review' => 0, 'derived' => 1, 'proven' => 2][$e['status']] ?? 3) as $code => $e)
            <li class="{{ ['proven' => 'ok', 'derived' => '', 'review' => 'wn'][$e['status']] }}"><details>
                <summary><b>{{ $e['label'] }}</b><bdi class="mono ltr">{{ $code }}</bdi><span>{{ ['proven' => 'مغطّى', 'derived' => 'مشتق', 'review' => 'يحتاج مراجعة'][$e['status']] }}، شدّة {{ ['info' => 'معلومة', 'notice' => 'ملحوظ', 'warning' => 'تحذير', 'high' => 'خطِر'][$e['severity']] ?? $e['severity'] }}</span></summary>
                <ul>@foreach ($e['actions'] as $a)<li><b>{{ $a['action'] }}</b> ({{ ['proven' => 'مغطّى', 'derived' => 'مشتق', 'review' => 'يحتاج مراجعة'][$a['status']] }}) — {{ $a['why'] }}</li>@endforeach</ul>
            </details></li>
        @empty
            <li class="se-calm">لا كتالوجَ أمنياً — SecurityEvents::CODES فارغ</li>
        @endforelse
    </ul></section>

{{-- (D-032) من قرأ السجل: أيُّ الوحدات تُسجَّل قراءتُها، وكم يبقى القيد --}}
@php
    $rdOn = array_keys(array_filter($reads['on'], fn ($m) => $m['until'] === null));
    $rdAll = array_merge(...array_values($reads['choices']));
    $rdPick = (array) old('modules', old('keep_days') === null ? $rdOn : []);
@endphp
<section class="se-sec" id="reads"><header><h3>من قرأ السجل</h3>
    <p>{{ $rdOn ? 'يُسجَّل من قرأ سجلّات: ' . implode('، ', array_map(fn ($k) => $rdAll[$k] ?? $k, $rdOn)) . '.' : 'لا تُسجَّل قراءةُ أيِّ وحدة.' }}</p></header>
    <details class="us-lift" @if ($errors->hasAny(['modules', 'modules.*', 'keep_days'])) open @endif><summary>اختر الوحدات ومدّةَ الحفظ</summary>
        <form class="us-form" method="POST" action="{{ route('audit.reads') }}">
            @csrf
            <fieldset><legend>الوحدات التي يُسجَّل من قرأ سجلّاتها</legend>
                @foreach ($reads['choices'] as $group => $mods)
                    <div class="us-wide" role="group" aria-label="{{ $group }}"><span>{{ $group }}</span><div class="us-cos">
                        @foreach ($mods as $k => $label)
                            <label><input type="checkbox" name="modules[]" value="{{ $k }}" @checked(in_array($k, $rdPick, true))><span>{{ $label }}</span></label>
                        @endforeach
                    </div></div>
                @endforeach
                @error('modules.*')<span class="ferr us-wide">{{ $message }}</span>@enderror
                <label><span>يبقى القيدُ كم يوماً؟</span><input class="inp ltr" type="number" name="keep_days" min="{{ \App\Support\Access\RecordReads::KEEP_MIN }}" max="3650" value="{{ old('keep_days', $reads['keep']) }}" required>
                    @error('keep_days')<span class="ferr">{{ $message }}</span>@enderror</label>
            </fieldset>
            <div class="formfoot"><button class="btn p">احفظ</button></div>
        </form>
    </details>
    <details class="ax-hid"><summary>ما الذي يُسجَّل؟</summary>
        <div class="sub">
            قيدٌ واحدٌ لكلِّ شخصٍ وسجلٍّ في الساعة: من قرأ، ومتى، ومن أيِّ باب، وأسماءُ الحقول التي عُرضت له. قيمُ الحقول لا تُحفظ.
            ويظهر القيدُ على صفحة السجل لمن له صلاحيةُ سجل التدقيق والسجلُّ في نطاقه.<br>
            <b>الأبواب</b>: {{ implode('، ', \App\Support\Access\RecordReads::DOORS) }}.<br>
            <b>ولا يُسجَّل</b> {{ \App\Support\Access\RecordReads::GAPS }}، ولا صفحةُ الموظف وتقاريرُه عن نفسه، ولا ما يُفتح برابط مشاركةٍ بلا حساب (له سجلُّه في غرفة البيانات). فخلوُّ السجل من القرّاء يعني أنه لم يُفتح من هذه الأبواب منذ بدأ التسجيل، لا أنّ أحداً لم يرَ منه شيئاً.
        </div>
    </details>
</section>

<details class="ax-hid"><summary>كيف يُقرأ هذا التحليل؟</summary>
    <div class="sub">
        <b>مغطّى</b>: صيغةُ الفعل لها موضعُ كتابةٍ <b>حرفيّ</b> في الشيفرة — إثباتُ وجودٍ لا إثباتُ تنفيذ.
        <b>مشتق</b>: التغطية بنيوية (سمةُ Auditable تكتب CRUD الوحدة، أو رادارُ المنع يكتب جدولَه) لا صيغةً حرفية.
        <b>يحتاج مراجعة</b>: المسحُ النصّيّ لا يُثبتها — قد يُبنى الفعلُ من متغيّرٍ وقد لا يُكتب أصلاً؛ تُراجَع بعينٍ بشرية.<br>
        فئاتُ النطاق (حذف/تصدير/مالية/…) تُشتقّ لكل قيدٍ كتابةً وقراءةً (WP-5.2) فلا تُعدّ ثغرات.
        والاحتفاظ: <b>{{ $retention['days'] > 0 ? $retention['days'] . ' يوماً (وصفاً معلَناً)' : 'للأبد' }}</b>
        — {{ $retention['policy'] !== '' ? $retention['policy'] : 'لا كودَ تقليمٍ لسجل التدقيق: المفتاح وصفُ سياسةٍ لا مقصّ' }}.
    </div>
</details>
@endsection
