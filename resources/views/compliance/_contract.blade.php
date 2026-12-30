{{-- التزاماتٌ من ملفّ العقد — يتوقّع $row (العقد). مسودةٌ بمقاطعها، والاختيارُ لإنسان --}}
@php
    use App\Support\Insights\Duties\ContractDuties;
    $cdU = auth()->user();
    $cdP = $row->trashed() ? null : ContractDuties::openFor($cdU, $row);
    $cdFiles = ! $row->trashed() && ContractDuties::may($cdU, $row) ? ContractDuties::files($cdU, $row) : collect();
    $cdTo = route('compliance.contract', $row->id);
@endphp
@if ($cdP || $cdFiles->isNotEmpty())
<section class="wq-box" id="followup"><h4>التزاماتٌ من ملفّ العقد</h4>
@if ($cdP)
    <p class="wq-nil">استُخرجت آليّاً. اقرأ مقطعَ كلِّ بندٍ قبل اختياره. ليست رأياً قانونيّاً.</p>
    <form method="POST" action="{{ $cdTo }}">@csrf<input type="hidden" name="do" value="apply">
        @foreach (ContractDuties::stored($cdP)['items'] as $i => $x)<div class="cb-pick"><label class="chk"><input type="checkbox" name="items[]" value="{{ $i }}"> أضفه</label>
            <div class="wq-invite"><label>الالتزام<input class="inp" name="title[{{ $i }}]" maxlength="200" value="{{ $x['title'] }}"></label><label>موعدُه<input class="inp mono" type="date" name="due[{{ $i }}]" value="{{ ($x['unsure'] ?? null) ? '' : $x['due'] }}"></label></div>
            <blockquote>«{{ $x['quote'] }}»</blockquote>@if ($x['every_months'])<small class="sub">يتكرّر كلَّ {{ \App\Support\Platform\Counted::of($x['every_months'], 'month') }}</small>@endif @if ($x['unsure'] ?? null)<small class="txt-bad">{{ $x['unsure'] }}</small>@elseif (! $x['due'])<small class="sub">لا تاريخَ مكتوباً في المقطع</small>@endif</div>@endforeach
        <button class="btn p">أضف المختار</button></form>
    <details class="wq-more"><summary>ارفض المسودة</summary><form method="POST" action="{{ $cdTo }}" class="wq-invite">@csrf<input type="hidden" name="do" value="reject"><label>السبب<input class="inp" name="reason" maxlength="290" required></label><button class="btn">ارفضها</button></form></details>
@endif
@if ($cdFiles->isNotEmpty())
    <form method="POST" action="{{ $cdTo }}" class="wq-invite">@csrf<input type="hidden" name="do" value="draft"><label>الملف<select class="inp" name="attachment">@foreach ($cdFiles as $a)<option value="{{ $a->id }}">{{ $a->original_name }}</option>@endforeach</select></label><button class="btn">{{ $cdP ? 'استخرج من جديد' : 'استخرج التزاماته' }}</button></form>
@endif
</section>
@endif
