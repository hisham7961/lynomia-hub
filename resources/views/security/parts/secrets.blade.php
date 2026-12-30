<section class="se-sec">
    <header><h3>أسرار تحتاج تدويراً <small>أول ١٠، الأقدمُ تدويراً</small></h3>
        <a class="btn ghost sm" href="{{ route('security.secrets') }}">صحّة الأسرار كاملةً ←</a></header>
    <ol class="se-mini">
        @forelse ($staleSecrets as $s)
            <li><a href="{{ route('m.show', ['vault', $s->id]) }}">{{ \Illuminate\Support\Str::limit($s->title, 30) }}</a>
                <span>{{ $s->type }} · {{ $s->rotated_at ? 'آخر تدوير ' . \Illuminate\Support\Carbon::parse($s->rotated_at)->diffForHumans() : 'لم يُدوَّر منذ إنشائه ' . \Illuminate\Support\Carbon::parse($s->created_at)->diffForHumans() }}</span></li>
        @empty
            <li class="se-calm">كل الأسرار محدّثة</li>
        @endforelse
    </ol>
</section>
