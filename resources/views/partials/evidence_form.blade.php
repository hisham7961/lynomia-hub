{{-- نموذجُ إسناد دليل. يتوقع $post و$do و$key (اختياريّ) --}}
@php use App\Support\Insights\Decisions\Evidence; $key ??= null; $was = fn ($k) => old('do') === $do && old('key') === $key ? old($k) : null; @endphp
<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="{{ $do }}">@if ($key)<input type="hidden" name="key" value="{{ $key }}">@endif
    <label>موقفه<select class="inp" name="role">@foreach (Evidence::ROLES as $k => $l)<option value="{{ $k }}" @selected($was('role') === $k)>{{ $l }}</option>@endforeach</select></label>
    <label>نوعه<select class="inp" name="kind">@foreach (Evidence::KINDS as $k => $l)<option value="{{ $k }}" @selected($was('kind') === $k)>{{ $l }}</option>@endforeach</select></label>
    <label>رابط السجل في النظام<input class="inp mono" name="link" maxlength="500" value="{{ $was('link') }}" placeholder="{{ url('m/projects') }}/…"></label>
    <label>أو رابط الصفحة العامة<input class="inp mono" type="url" name="url" maxlength="500" value="{{ $was('url') }}"></label>
    <label>يوم رؤيتها<input class="inp mono" type="date" name="seen_on" max="{{ today()->toDateString() }}" value="{{ $was('seen_on') }}"></label>
    <label>صالح حتى<input class="inp mono" type="date" name="valid_until" value="{{ $was('valid_until') }}"></label>
    <label>ما الذي يقوله؟<textarea class="inp" name="statement" rows="2" maxlength="2000">{{ $was('statement') }}</textarea></label>
    <button class="btn p">أسند الدليل</button></form>
