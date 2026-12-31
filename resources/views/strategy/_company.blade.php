{{-- اختيارُ الشركة في صفحات السوق والحضور والقيمة. يتوقع $companies و$company و$to (اسمُ المسار) و$with (اختياريّ) --}}
@if (count($companies) > 1)
<form method="GET" action="{{ route($to, $with ?? []) }}" class="sl-ask" aria-label="اختيار الشركة">
    <label>الشركة <select class="inp" name="company" data-submit-on-change>@foreach ($companies as $id => $c)<option value="{{ $id }}" @selected($id === $company)>{{ $c }}</option>@endforeach</select></label><button class="btn">عرض</button></form>
@endif
