{{-- ختمُ القرار: يظهر حين يُحسم الطلب، والرفضُ كلمةٌ لا لونٌ وحدَه. وما أُغلق بلا قرارٍ يُقال كيف أُغلق --}}
@if (! $pending && ! $apHid('status'))
    @php $apSaid = \App\Support\Platform\Approvals\ApprovalLife::CLOSED[$row->closed_as] ?? (string) $row->status; @endphp
    <span class="apstamp {{ $apOk ? '' : 'no' }}" @if ($row->closed_as) style="color:var(--text-2)" @endif aria-label="{{ $row->closed_as ? 'أُغلق' : 'القرار' }}: {{ $apSaid }}">{{ $apSaid }}</span>
@endif
