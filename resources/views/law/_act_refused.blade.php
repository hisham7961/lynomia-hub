{{-- آخرُ طلبٍ رُدّ، ولم يُطلب بعده --}}
@if ($p['refused'])<p class="wq-say wn">{{ $who($p['refused'], 'ردّه') }}@if ($p['refused']['why']) السبب: {{ $p['refused']['why'] }}@endif</p>@endif
