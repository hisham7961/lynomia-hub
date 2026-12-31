{{-- من ينتظر من في هذه المراسلة --}}
@if (! $row->trashed() && ! hub_is_client(auth()->user()) && ($p = \App\Support\Law\LetterPage::of(auth()->user(), $row)))@include('law._letter', ['p' => $p, 'l' => $row])@endif
