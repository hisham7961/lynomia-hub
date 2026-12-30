{{-- جدولُ محاولاتِ تسليمِ دفعٍ — لا أسرار (هويّاتٌ وحالةٌ وصنفُ خطأٍ فقط) --}}
@php $dt = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('m-d H:i') : '—'; @endphp
<ol class="tc-shots">
    @forelse ($rows as $d)
        <li class="{{ in_array($d->status, ['sent', 'delivered'], true) ? 't-ok' : ($d->status === 'failed' ? 't-bad' : 't-g') }}">
            <time class="mono">{{ $dt($d->attempted_at ?: $d->queued_at) }}</time><span class="tc-lamp mono">{{ $d->status }}</span>
            <span>{{ $d->provider ?: '—' }}</span><span>{{ $d->attempts }} محاولات</span><span class="mono">{{ $d->error_category ?: 'بلا خطأ' }}</span></li>
    @empty
        <li class="nil">لا تسليماتٍ مُسجّلة</li>
    @endforelse
</ol>
