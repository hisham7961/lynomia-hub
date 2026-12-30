{{-- إسنادُ مصدرٍ إلى شركة. المتغيّرات: $s (المصدر)، $keeps، $like، $to (الشركةُ المقترحة) --}}
@php
    $isThis = old('of') === (string) $s->id;
    $company = $isThis ? old('company') : ($s->state === 'given' ? (string) $s->company_id : $to);
@endphp
<form method="POST" action="{{ route('connect.source.give', $s->id) }}" class="wq-invite">@csrf<input type="hidden" name="of" value="{{ $s->id }}">
    <label>الشركة <select class="inp" name="company" required><option value="">اختر</option>@foreach ($keeps as $id => $n)<option value="{{ $id }}" @selected($company === $id)>{{ $n }}</option>@endforeach</select></label>
    <label>منطقته الزمنية <input class="inp" name="zone" list="zones-{{ $s->id }}" dir="ltr" value="{{ $isThis ? old('zone') : ($s->zone ?: 'Asia/Kuwait') }}" required maxlength="60"><small>{{ $s->zone ? 'كما ذكرها المزود' : 'لم يذكرها المزود. هي التي يحسب بها أيامه' }}</small></label>
    <datalist id="zones-{{ $s->id }}">@foreach (['Asia/Kuwait', 'Asia/Riyadh', 'Asia/Dubai', 'Asia/Qatar', 'Asia/Bahrain', 'Asia/Muscat', 'Asia/Amman', 'Africa/Cairo', 'Europe/Istanbul', 'Europe/London', 'America/New_York', 'America/Los_Angeles', 'UTC'] as $zone)<option value="{{ $zone }}"></option>@endforeach</datalist>
    @unless ($s->currency)<label>عملته <input class="inp" @if ($isThis) id="f-settings.currency" @endif name="currency" dir="ltr" value="{{ $isThis ? old('currency') : '' }}" maxlength="3" placeholder="KWD"><small>لم يذكرها المزود</small></label>@endunless
    @if ($isThis && $like && $like['why'] !== 'read_already')
    <fieldset class="wide"><legend>هل هو المصدر الذي قُرئ من قبل؟</legend>
        @if ($like['why'] === 'was_read_before')@foreach ($like['those'] as $id => $n)<label class="chk"><input type="radio" name="goes_on_from" value="{{ $id }}"> نعم، هو «{{ $n }}». تُستكمل قراءته</label>@endforeach @endif
        <label class="chk"><input type="checkbox" name="is_another" value="1"> لا، هو مصدر آخر</label></fieldset>
        @if ($like['hidden'])<p class="wq-nil wide">ومثله عند شركة لا تراها. من يراهما يستطيع أن يقول إن كان هو نفسه.</p>@endif
    @endif
    <button class="btn p">أسنده إلى الشركة</button>
</form>
