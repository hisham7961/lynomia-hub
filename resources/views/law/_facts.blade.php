{{-- ما هو مكتوبٌ بنداً بنداً. $rows: البند ⇒ حقائقُه (وقد يكون فارغاً)، و$write رابطُ الكتابة في البند أو null، و$to رابطُ الحقيقة --}}
@php use App\Support\Law\Facts\FactKey; @endphp
@foreach ($rows as $k => $some)<div id="{{ $k }}"><dt>{{ FactKey::many($k) }}@if ($url = $write($k))<a href="{{ $url }}">{{ count($some) ? 'أضف' : 'اكتب' }}</a>@endif</dt>
    <dd>@if (count($some))<ul class="lw-l">@foreach ($some as $f)@include('law._fact', ['f' => $f, 'src' => $sources[$f->id], 'to' => $to($f)])@endforeach</ul>@else<span class="sub">لم يُكتب شيءٌ {{ $isPast ? 'لذلك اليوم' : 'بعد' }}.</span>@endif</dd></div>@endforeach
