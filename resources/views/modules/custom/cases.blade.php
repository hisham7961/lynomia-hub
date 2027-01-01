{{-- ما ينتظر القضيةَ، وما كلّفته --}}
@if (! $row->trashed() && ! hub_is_client(auth()->user()))@include('law._case', ['p' => \App\Support\Law\CasePage::of(auth()->user(), $row), 'c' => $row])@endif
@include('law.advisers._on', ['a' => $row->trashed() ? null : \App\Support\Law\Advisers\AdviserPage::on(auth()->user(), 'cases', (string) $row->id)])
