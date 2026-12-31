{{-- حقولُ الشروط لدورٍ واحد. المتغيّرات: $key، $role، $people (الشركة ⇒ أشخاص)، $names (الشركات)، $was (نسخةٌ يُبدأ منها) --}}
@php
    $mine = old('role') === $key; $was = $was ?? null;
    $v = fn (string $k, $d) => $mine ? old($k, $d) : $d;
    $skills = (array) ($mine ? old('skills', []) : ($was ? array_column($was['skills'], 'key') : $role['skills']));
    $level = (int) $v('level', $was['level'] ?? 1);
@endphp
<div class="row">
    <label>الشخص المسؤول
        <select name="responsible" class="inp" required><option value="">اختر</option>
            @foreach ($people as $co => $list)<optgroup label="{{ $names[$co] ?? '' }}">@foreach ($list as $id => $n)<option value="{{ $id }}" @selected($id === $v('responsible', $was['responsible']['id'] ?? ''))>{{ $n }}</option>@endforeach</optgroup>@endforeach
        </select><small>يعمل بصلاحياته هو، ولا يرى أكثر مما يراه</small></label>
    <label>سقف كلفة الجولة (دولار)<input class="inp ltr" name="run_cap" inputmode="decimal" required value="{{ $v('run_cap', $was['run_cap'] ?? '0.2') }}"></label>
    <label>سقف كلفة الشهر (دولار)<input class="inp ltr" name="month_cap" inputmode="decimal" required value="{{ $v('month_cap', $was['month_cap'] ?? '5') }}"></label>
</div>
<fieldset class="wf-set"><legend>ما يقرؤه</legend>
    @foreach ([...$role['skills'], ...(\App\Support\Ai\Workforce\OfficeKnowledge::ready() ? \App\Support\Ai\Workforce\Roles::COMMON : [])] as $s)<label><input type="checkbox" name="skills[]" value="{{ $s }}" @checked(in_array($s, $skills, true))> {{ \App\Support\Ai\Workforce\Roles::skill($s) }}</label>@endforeach</fieldset>
<fieldset class="wf-set"><legend>مستوى الاستقلالية</legend>
    @foreach (\App\Support\Ai\Workforce\Acts::LEVEL_WORDS as $n => $w)<label><input type="radio" name="level" value="{{ $n }}" @checked($level === $n)> {{ $n }}. {{ $w }}</label>@endforeach
    <label class="wf-when">موعد دورته في المستوى الثالث <select name="cadence" class="inp">@foreach (\App\Support\Ai\Workforce\Staff::CADENCES as $k => $w)<option value="{{ $k }}" @selected($k === $v('cadence', $was['cadence'] ?? 'weekly'))>{{ $w }}</option>@endforeach</select></label></fieldset>
<label>توجيهات (اختيارية)<textarea class="inp" name="instructions" rows="2" maxlength="1000" placeholder="مثال: ابدأ بالأصناف الأسرع نفاداً">{{ $v('instructions', $was['instructions'] ?? '') }}</textarea></label>
