{{-- ما يُقدَّم للجهة عن كلِّ فترة --}}
@if (! $row->trashed() && ! hub_is_client(auth()->user()) && ($p = \App\Support\Insights\Duties\Filings\FilingActions::panel(auth()->user(), $row)))@include('compliance._filing', ['p' => $p])
@elseif (! hub_is_client(auth()->user()) && ($p = \App\Support\Insights\Duties\Filings\FilingActions::stranded(auth()->user(), $row)))@include('compliance._filing_off', ['p' => $p])
@endif
