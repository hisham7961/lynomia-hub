{{-- القائمتان بأعمدة الشركات. $sheet $names $c $owners --}}
@php use App\Support\Group\Statement; @endphp
@foreach (['income' => 'قائمةُ الدخل', 'balance' => 'الميزانية'] as $k => $title)
<h3 class="lw-h">{{ $title }}</h3>
<div class="tblwrap sl-docs"><table class="tbl cg-t cg-s"><caption class="vh">{{ $title }}، {{ Statement::currency($c) }}</caption><thead><tr><th scope="col">{{ Statement::currency($c) }}</th>@foreach ($sheet['columns'] as $col)<th scope="col">{{ $names[$col] }}</th>@endforeach<th scope="col">المجموعة</th></tr></thead><tbody>
    @foreach ($sheet[$k] as $r)@if ($r['level'] === 'heading')<tr class="heading"><th scope="rowgroup" colspan="{{ count($sheet['columns']) + 2 }}">{{ $r['label'] }}</th></tr>@else<tr class="{{ $r['level'] }}"><th scope="row">{{ $r['label'] }}</th>@foreach ($sheet['columns'] as $col)<td><bdi dir="ltr">{{ ($r['cells'][$col] ?? null) === null ? '' : Statement::money($r['cells'][$col]) }}</bdi></td>@endforeach<td><b><bdi dir="ltr">{{ Statement::money($r['total']) }}</bdi></b></td></tr>@endif @endforeach
</tbody></table></div>
@endforeach
