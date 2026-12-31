{{-- الشركةُ والمدة. يتوقع $to و$companies و$company و$days --}}
<form method="GET" action="{{ $to }}" class="sl-ask" aria-label="اختيار الشركة والمدة">
    @if (count($companies) > 1)<label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $c)<option value="{{ $id }}" @selected($id === $company)>{{ $c }}</option>@endforeach</select></label>@else<input type="hidden" name="company" value="{{ $company }}">@endif
    <label>المدة <select class="inp" name="days" data-submit-on-change>@foreach (\App\Support\Insights\Strategy\Flow\FlowBook::DAYS as $d => $label)<option value="{{ $d }}" @selected($d === $days)>{{ $label }}</option>@endforeach</select></label>
    <button class="btn">عرض</button></form>
