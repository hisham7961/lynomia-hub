{{-- ما ينقص المحضرَ ومن يعتمده، وقسمةُ أرباحه --}}
@if (! $row->trashed() && ! hub_is_client(auth()->user()) && ($p = \App\Support\Law\ActPage::of(auth()->user(), $row)))@include('law._act', ['p' => $p, 'a' => $row])@endif
