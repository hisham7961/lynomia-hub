@extends('layouts.app')
@section('title', $e ? 'عدّل الكيان' : 'ابدأ ملفَّ كيان')
@section('content')
@php
    use App\Models\LegalEntity;
    use App\Support\Law\EntityDesk;
    $was = fn (string $f) => old($f, $now[$f] ?? null);
    $draft = ! $e || $e->status === 'draft'; $see = fn (string $f) => ! in_array($f, $hidden, true); $L = EntityDesk::SAYS;
    $back = $e ? route('law.entity', $e->id) : ($for ? route('m.show', ['companies', $for->id]) : route('law.index'));
@endphp
<div class="lx-head" style="--mh:var(--teal)"><span class="lx-ico" aria-hidden="true">🏛️</span><div><h2>{{ $e ? 'عدّل الكيان' : 'ابدأ ملفَّ كيان' }}</h2><p>{{ $for ? 'لشركة ' . ($forName ?? '') . '. مُلئ ممّا في صفحتها، فراجعه على السجل التجاري قبل الحفظ.' : ($e ? 'الملاكُ والمديرون والعنوان حقائقُ تُكتب في الملفّ، لكلٍّ تاريخُه.' : 'اكتبه كما في السجل التجاري. وما لا تعرفه اتركه فارغاً.') }}</p></div><div class="spacer"></div><a class="btn ghost" href="{{ $back }}">عُد بلا حفظ</a></div>

<form method="POST" action="{{ $e ? route('law.act', $e->id) : route('law.store') }}" class="sl-next">@csrf
    @if ($e)<input type="hidden" name="do" value="save">@elseif ($for)<input type="hidden" name="company" value="{{ $for->id }}">@endif
    <h3>من هو</h3>
    <div class="sl-task">
        <label>النوع<select class="inp" name="kind" id="f-kind">@foreach (LegalEntity::KINDS as $k => $x)<option value="{{ $k }}" @selected(($was('kind') ?? 'registered') === $k)>{{ $x }}</option>@endforeach</select></label>
        @if ($see('name_ar'))<label class="lw-w">{{ $L['name_ar'] }}<input class="inp" name="name_ar" id="f-name_ar" maxlength="200" value="{{ $was('name_ar') }}"></label>@endif
        @if ($see('name_en'))<label class="lw-w">{{ $L['name_en'] }}<input class="inp" dir="ltr" name="name_en" id="f-name_en" maxlength="200" value="{{ $was('name_en') }}"></label>@endif
        @if ($see('country'))<label>{{ $L['country'] }}<select class="inp" name="country" id="f-country" required><option value="">اختر</option>@foreach ($countries as $k => $x)<option value="{{ $k }}" @selected($was('country') === $k)>{{ $x }}</option>@endforeach</select></label>@endif
        <label>{{ $L['place'] }}<input class="inp" name="place" id="f-place" maxlength="120" value="{{ $was('place') }}" placeholder="مثل: دبي، أو مركز دبي المالي"></label>
        @if ($see('form'))<label>{{ $L['form'] }}<input class="inp" name="form" id="f-form" maxlength="60" value="{{ $was('form') }}" list="lw-forms"></label><datalist id="lw-forms">@foreach ($forms as $x)<option value="{{ $x }}">@endforeach</datalist>@endif
        @if ($see('registration_no'))<label>{{ $L['registration_no'] }}<input class="inp mono" dir="ltr" name="registration_no" id="f-registration_no" maxlength="96" value="{{ $was('registration_no') }}"></label>@endif
        @if ($see('tax_no'))<label>{{ $L['tax_no'] }}<input class="inp mono" dir="ltr" name="tax_no" id="f-tax_no" maxlength="96" value="{{ $was('tax_no') }}"></label>@endif
        @if ($see('currency'))<label>{{ $L['currency'] }}<input class="inp mono" dir="ltr" name="currency" id="f-currency" maxlength="12" value="{{ $was('currency') }}" placeholder="KWD"></label>@endif
        @if ($see('formed_on'))<label>{{ $L['formed_on'] }}<input class="inp mono" type="date" name="formed_on" id="f-formed_on" max="{{ today()->toDateString() }}" value="{{ $was('formed_on') }}"></label>@endif
        @if ($e && ! $draft)<label>{{ $L['status'] }}<select class="inp" name="status" id="f-status">@foreach (array_diff_key(LegalEntity::STATUSES, ['draft' => 1]) as $k => $x)<option value="{{ $k }}" @selected($was('status') === $k)>{{ $x }}</option>@endforeach</select></label>
        <label>{{ $L['dissolved_on'] }}<input class="inp mono" type="date" name="dissolved_on" id="f-dissolved_on" max="{{ today()->toDateString() }}" value="{{ $was('dissolved_on') }}"></label>@endif
        <label class="wide">ملاحظات<textarea class="inp" name="notes" rows="2" maxlength="5000">{{ $was('notes') }}</textarea></label>
        @if ($errors->has('another'))<label class="chk wide" id="f-another"><input type="checkbox" name="another" value="1"> كيانٌ آخر يحمل الاسمَ نفسَه</label>@endif
    </div>
    @if ($e && ! $draft)
    <fieldset class="lw-how"><legend>لماذا تعدّله؟</legend>
        <label><input type="radio" name="how" value="change" @checked(old('how', 'change') === 'change')> تغيّر في الواقع من يوم <input class="inp mono" type="date" name="from" id="f-from" max="{{ today()->toDateString() }}" value="{{ old('from') }}" aria-label="يومُ التغيير"></label>
        <label><input type="radio" name="how" value="correct" @checked(old('how') === 'correct')> كان مكتوباً خطأً، وهو <input class="inp" name="reason" id="f-reason" maxlength="300" value="{{ old('reason') }}" aria-label="ما الخطأ"></label>
        <p class="wq-nil">التغييرُ يحفظ ما كان إلى الليلة التي قبله، فيُقرأ يومٌ مضى كما كان. والتصحيحُ يمحو الخطأ ويبقى سببُه في التدقيق.</p></fieldset>
    @endif
    <p><button class="btn p">{{ $e ? 'احفظ' : 'ابدأ الملفّ' }}</button></p>
</form>
@if ($e && $e->isDisposable())
<form method="POST" action="{{ route('law.act', $e->id) }}">@csrf<input type="hidden" name="do" value="discard"><button class="btn ghost" data-confirm="حذف مسودة «{{ $name }}» بما فيها؟ لا تُستعاد.">احذف المسودة</button></form>
@endif
@endsection
