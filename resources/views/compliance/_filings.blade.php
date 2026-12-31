{{-- سجلُّ التقديمات لشركة: $list صفحةٌ من `FilingBook::forReader` --}}
@php use App\Models\ComplianceFiling; @endphp
@if ($list->isEmpty())<p class="wq-nil">لم يُفتح تقديمٌ لهذه الشركة بعد. يُفتح من صفحة الالتزام في سجل الامتثال.</p>
@else
<p class="wq-say">يُقدَّم خارج النظام بيد إنسان، ويُسجَّل هنا بإيصاله.</p>
<div class="tblwrap cb-t"><table class="tbl"><thead><tr><th scope="col">ما يُقدَّم</th><th scope="col">الفترة</th><th scope="col">الحال</th><th scope="col">الموعد</th><th scope="col">بقول من</th></tr></thead><tbody>
    @foreach ($list as $f)<tr><td><a href="{{ route('m.show', ['compliance', $f['item_id']]) }}#filings">{{ $f['title'] }}</a><small class="sub cb-l">{{ implode('، ', array_filter([$f['authority'], $f['entity'] ?? 'كيانٌ لا يظهر لحسابك'])) }}</small></td>
        <td><bdi>{{ $f['from'] }}</bdi><small class="sub cb-l">إلى <bdi>{{ $f['to'] }}</bdi>@if ($f['amends'])، تصحيح@endif</small></td>
        <td><span class="bdg {{ $f['done'] ? 'ok' : ($f['state'] === 'dropped' ? '' : 'wn') }}">{{ $f['state'] === 'filed' && ! $f['done'] ? 'قُدّم، وسقط إيصالُه' : ComplianceFiling::STATES[$f['state']] }}</span><small class="sub cb-l">{{ $f['filed_on'] ? 'في ' . $f['filed_on'] : ($f['ended'] ?? $f['needs']) }}</small>@if ($f['result'])<small class="sub cb-l">{{ ComplianceFiling::RESULTS[$f['result']] }} في {{ $f['result_on'] }}</small>@endif</td>
        <td>@if ($f['due'])<bdi>{{ $f['due'] }}</bdi>@else — @endif</td>
        <td>{{ $f['basis']['says'] }}@if ($f['basis']['stands'] === false)<small class="sub cb-l">{{ $f['basis']['why'] }}</small>@endif</td></tr>@endforeach</tbody></table></div>
{{ $list->links('partials.pagination') }}@endif
