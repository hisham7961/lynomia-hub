{{-- فترةٌ كما تُقرأ. $d: from وto --}}
<bdi dir="ltr">{{ $d['from'] }}</bdi>@if ($d['from'] !== $d['to']) إلى <bdi dir="ltr">{{ $d['to'] }}</bdi>@endif
