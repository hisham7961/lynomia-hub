{{-- اختيارُ الشركة في صفحةٍ لشركةٍ واحدة. المتغيّرات: $companies، $co، $to (اسمُ المسار) --}}
@if (count($companies) > 1)
<nav class="wf-wide" aria-label="الشركة">@foreach ($companies as $id => $n)<a class="btn sm {{ $id === $co ? 'p' : 'ghost' }}" @if ($id === $co) aria-current="page" @endif href="{{ route($to, ['company' => $id]) }}">{{ $n }}</a>@endforeach</nav>
@endif
