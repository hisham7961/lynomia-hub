{{-- ما ينقص المحضرَ ومن يعتمده، وقسمةُ أرباحه --}}
@if (! $row->trashed() && ! hub_is_client(auth()->user()))@include('law._act', ['p' => \App\Support\Law\ActPage::of(auth()->user(), $row), 'a' => $row])@endif
