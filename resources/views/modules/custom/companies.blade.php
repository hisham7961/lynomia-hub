{{-- «الكيان القانوني» في صفحة الشركة. لا شيءَ لمن لا يقرأ ملفَّها، ولا حيث القدرةُ مطفأة --}}
@php $lw = $row->trashed() ? null : \App\Support\Law\EntityPage::panel(auth()->user(), (string) $row->id); @endphp
@if ($lw)@include('law._panel', ['p' => $lw])@endif
