<section class="se-sec">
    <header><h3>ما خرج من النظام <small>آخر ٨ تصديرات</small></h3></header>
    <ol class="se-mini">
        @forelse ($exports as $e)
            <li><b>{{ $e->uname ?? '—' }}</b> {{ hub_mod($e->module)['label'] ?? $e->module }}
                <span>{{ $e->name }} · {{ \Illuminate\Support\Carbon::parse($e->created_at)->diffForHumans() }} · <bdi class="mono ltr">{{ $e->ip }}</bdi></span></li>
        @empty
            <li class="se-calm">لا عمليات تصدير بعد</li>
        @endforelse
    </ol>
</section>
