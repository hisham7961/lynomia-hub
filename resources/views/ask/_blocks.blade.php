{{-- ما بناه الخادمُ من قراءته: `$blocks` من `AskBlocks::of`. كلُّه نصٌّ مهروب --}}
@foreach ($blocks as $b)
    @if ($b['kind'] === 'figure')
        <div class="aq-fig aq-one"><b><bdi dir="ltr">{{ $b['value'] }}</bdi></b><div>{{ $b['title'] }}<small>{{ $b['note'] }}.</small></div><a class="btn sm" href="{{ $b['url'] }}">{{ $b['open'] }}</a></div>
    @else
        <div class="aq-fig"><div class="aq-cap">{{ $b['title'] }}<small>{{ $b['note'] }}.</small></div><div class="tblwrap"><table class="tbl" aria-label="{{ $b['title'] }}">
            <thead><tr>@foreach ($b['columns'] as $c)<th scope="col">{{ $c['label'] }}</th>@endforeach</tr></thead>
            <tbody>@foreach ($b['rows'] as $r)<tr>@foreach ($r['cells'] as $i => $v)<td>@if ($i === 0)<a href="{{ route('m.show', [$b['module'], $r['id']]) }}">{{ $v ?? 'بلا اسم' }}</a>@elseif ($b['columns'][$i]['money'])<bdi>{{ $v ?? '—' }}</bdi>@elseif (in_array($b['columns'][$i]['type'], ['num', 'date', 'dt'], true))<bdi dir="ltr">{{ $v ?? '—' }}</bdi>@else{{ $v ?? '—' }}@endif</td>@endforeach</tr>@endforeach</tbody></table></div>
            <p><a class="btn sm" href="{{ $b['url'] }}">{{ $b['open'] }}</a></p></div>
    @endif
@endforeach
