{{-- جدولُ جلساتٍ آمن (لا تجزئةَ رمزٍ) — يُشارَك بين القائمة وجهاز 360. paged=true ⇒ مُصفَّح. --}}
@php $dt = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('m-d H:i') : '—'; @endphp
<ul class="tc-sess">
    @forelse ($rows as $s)
        @php $st = \App\Support\Mobile\MobilePlatform::sessionStatus($s); @endphp
        <li class="{{ ['ok' => 't-ok', 'wn' => 't-wn', 'bad' => 't-bad'][$st['tone']] ?? 't-g' }}">
            <i aria-hidden="true"></i>
            <div><b>{{ $s->user?->name ?? '—' }}</b><small>{{ $s->platform ?: '—' }} · إصدار {{ $s->app_version ?: '—' }} · <span class="mono">{{ $s->last_ip ?: '—' }}</span></small></div>
            <span>آخر استعمال <b class="mono">{{ $dt($s->last_used_at) }}</b></span>
            <span class="tc-lamp">{{ $st['label'] }}</span>
            <div class="crow">
                <a class="btn ghost xs" href="{{ route('mobileplatform.index', ['tab' => 'devices', 'session' => $s->id]) }}">تفتيش</a>
                @unless ($s->revoked_at)
                    <form method="POST" action="{{ route('mobileplatform.session.revoke', $s->id) }}" class="inline"
                          data-confirm-native="إبطالُ الجلسة؟">@csrf<button class="btn ghost xs" type="submit">إبطال</button></form>
                @endunless
            </div>
        </li>
    @empty
        <li class="nil">لا جلساتٍ مطابقة</li>
    @endforelse
</ul>
@if (! empty($paged)){{ $rows->links('partials.pagination_simple') }}@endif
