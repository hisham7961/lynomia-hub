{{-- رادارُ الكشف الحيّ: من طرق باباً لا يملك مفتاحه — وصولٌ مرفوض (٤٠٣) وتخمينُ روابط --}}
<section class="se-sec">
    <header><h3>رادار الكشف الحيّ <small>من طرق باباً لا يملك مفتاحه، ٧ أيام</small></h3>
        <p><b class="{{ $radar['total'] ? 'bad' : '' }}">{{ $radar['total'] }}</b> محاولة مرفوضة من <b>{{ $radar['ips'] }}</b> عنوان، <b>{{ $radar['anon'] }}</b> من غير مستخدم</p>
        <a class="btn ghost sm" href="{{ route('security.ips') }}">ذكاء العناوين ←</a></header>
    @if ($threats->count())
        <div class="se-warn"><b>عناوين تكرّر الطرق</b> <span>تعدُّدُ الأهداف تقصٍّ لا خطأ: راجعها وفكّر في حصر الوصول بالشبكة.</span>
            <ul>@foreach ($threats as $t)<li><bdi class="mono ltr">{{ $t->ip }}</bdi> — {{ $t->hits }} محاولة على {{ $t->targets }} مسار{{ (int) $t->anon ? '، ' . $t->anon . ' من غير مستخدم' : '' }}</li>@endforeach</ul></div>
    @endif
    <ol class="se-log">
        @forelse ($denials as $d)
            <li class="{{ $d->kind === 'تخمين رابط' ? 'wn' : 'bad' }}"><time>{{ \Illuminate\Support\Carbon::parse($d->created_at)->diffForHumans() }}</time>
                <span><b>{{ $d->uname ?? 'زائرٌ غير مستخدم' }}</b> {{ $d->kind }}</span>
                <bdi class="mono ltr" title="{{ $d->path }}">{{ $d->method }} {{ \Illuminate\Support\Str::limit($d->path, 44) }}</bdi>
                <bdi class="mono ltr">{{ $d->ip ?: '—' }}</bdi></li>
        @empty
            <li class="se-calm">لا محاولات وصولٍ مرفوضة. الرادار صافٍ.</li>
        @endforelse
    </ol>
</section>
