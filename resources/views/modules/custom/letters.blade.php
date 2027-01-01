{{-- من ينتظر من في هذه المراسلة --}}
@if (! $row->trashed() && ! hub_is_client(auth()->user()) && ($p = \App\Support\Law\LetterPage::of(auth()->user(), $row)))@include('law._letter', ['p' => $p, 'l' => $row])@endif
@if (! $row->trashed() && ($papers = \App\Support\Law\LetterReading::papers(auth()->user(), $row)) !== [])
<section class="sl-why" aria-labelledby="lw-read"><h3 id="lw-read">اقرأ الكتاب واقترح منه</h3>
    <p class="sub">يُقترح المُرسلُ والرقمُ والتاريخُ وموعدُ الردّ، كلٌّ بسطره من الملفّ. ولا يُحفظ شيءٌ حتى تراجعه وتحفظه.</p>
    <div class="wq-do">@foreach ($papers as $a)<a class="btn" href="{{ route('m.edit', ['letters', $row->id]) }}?paper={{ $a->id }}">{{ $a->original_name }}</a>@endforeach</div></section>
@endif
