<section class="se-sec">
    <header><h3>الداخلون وأجهزتهم <small>أول ٢٥، الأحدثُ ظهوراً</small></h3>
        <a class="btn ghost sm" href="{{ route('security.sessions') }}">مركز الجلسات ←</a>
        <a class="btn ghost sm" href="{{ route('security.devices') }}">الأجهزة ←</a></header>
    <ul class="se-shelf">
        @forelse ($sessions as $s)
            <li class="{{ $s->revoked ? 'off' : '' }}">
                @include('security.parts.dev', ['ua' => $s->device, 'st' => $s->revoked ? 'off' : ($s->live ? 'live' : 'idle')])
                <b>{{ $s->uname ?? '—' }}</b>
                <span class="se-st">{{ $s->revoked ? 'مُنهاة' : ($s->live ? 'نشطة الآن' : 'خاملة') }}@if ($s->mine) · جلستك@endif</span>
                <p title="{{ $s->device }}"><bdi class="mono ltr">{{ $s->ip ?: 'بلا عنوان' }}</bdi><br>دخلت {{ \Illuminate\Support\Carbon::parse($s->started_at)->diffForHumans() }}@if ($s->last_seen_at)<br>آخر ظهور {{ \Illuminate\Support\Carbon::parse($s->last_seen_at)->diffForHumans() }}@endif</p>
                @unless ($s->revoked || $s->mine)
                    <form method="POST" action="{{ route('security.session.revoke', $s->id) }}"
                          data-confirm="إنهاء هذه الجلسة؟ يخرج الجهاز عند أول طلب، ورمز «تذكّرني» يُدوَّر فتُنهى بقية أجهزة هذا المستخدم أيضاً.">
                        @csrf<button class="btn ghost xs dn">أنهِ الجلسة</button>
                    </form>
                @endunless
            </li>
        @empty
            <li class="se-calm">لا جلسات مسجلة</li>
        @endforelse
    </ul>
</section>
