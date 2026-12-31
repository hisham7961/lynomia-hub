{{-- قيمةُ حقيقةٍ واحدة. $x من `Change::$facts` --}}
@if ($x['value'] === null)<span class="sub">غيرُ معلوم</span>@elseif ($x['type'] === 'money'){{ $fig($x['value'], $x['currency']) }}@elseif ($x['type'] === 'percent')<bdi dir="ltr">{{ $x['value'] }}%</bdi>@elseif ($x['type'] === 'text'){{ $x['value'] }}@else<bdi dir="ltr">{{ $x['value'] }}</bdi>@endif
