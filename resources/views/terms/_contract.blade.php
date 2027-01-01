{{-- بابُ بنود العقد من صفحته — يتوقّع $row (العقد) --}}
@if (! $row->trashed() && \App\Support\Law\Terms\TermScope::contract(auth()->user(), (string) $row->id) !== null)
<section class="wq-box"><h4>بنود العقد</h4><p class="wq-nil">السعرُ والدفعاتُ والمواعيدُ بمقاطعها، وما فُوتر ودُفع منها.</p><div class="wq-do"><a class="btn ghost sm" href="{{ route('terms.show', $row->id) }}">افتح البنود</a></div></section>
@endif
