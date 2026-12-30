<section class="se-sec">
    <header><h3>مستخدمون خاملون <small>أول ١٠، +٦٠ يوماً بلا دخول</small></h3></header>
    <ol class="se-mini">
        @forelse ($idleUsers as $u)
            <li><b>{{ $u->name }}</b>@unless ($u->totp_enabled) <em title="بلا مصادقة ثنائية">بلا 2FA</em>@endunless
                <span><bdi class="mono ltr">{{ $u->email }}</bdi> · {{ $u->last_login_at ? 'آخر دخول ' . \Illuminate\Support\Carbon::parse($u->last_login_at)->diffForHumans() : 'لم يدخل قط' }}</span>
                <form method="POST" action="{{ route('security.user.revoke', $u->id) }}"
                      data-confirm="إنهاء كل جلسات «{{ $u->name }}» على كل الأجهزة؟">
                    @csrf<button class="btn ghost xs">أنهِ جلساته</button>
                </form></li>
        @empty
            <li class="se-calm">الجميع نشطون</li>
        @endforelse
    </ol>
    @if ($idleUsers->count())<p class="se-foot">أوقف من لم يعد يحتاج الوصول من صفحة <a href="{{ route('users.index', ['idle' => 1]) }}">المستخدمون</a>.</p>@endif
</section>
