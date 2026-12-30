{{-- ختمُ القرار: يظهر حين يُحسم الطلب، والرفضُ كلمةٌ لا لونٌ وحدَه --}}
@if (! $pending && ! $apHid('status'))<span class="apstamp {{ $apOk ? '' : 'no' }}" aria-label="القرار: {{ $row->status }}">{{ $row->status }}</span>@endif
