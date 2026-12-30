<section class="se-sec">
    <header><h3>آخر المحاولات الفاشلة</h3></header>
    @if ($knocking->count())
        <div class="se-warn"><b>عناوين تطرق أكثر من حساب</b> <span>تخمينٌ لا نسيان، والقفل مربوطٌ بالبريد لا بالعنوان فقد يكون إقفالاً متعمَّداً.</span>
            <ul>@foreach ($knocking as $k)<li><bdi class="mono ltr">{{ $k->ip }}</bdi> — {{ $k->hits }} محاولة على {{ $k->targets }} حساباً</li>@endforeach</ul></div>
    @endif
    <ol class="se-mini">
        @forelse ($failed as $f)
            <li title="{{ $f->device }}"><bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($f->name, 28) }}</bdi><span><bdi class="mono ltr">{{ $f->ip }}</bdi> · {{ \Illuminate\Support\Carbon::parse($f->created_at)->diffForHumans() }}</span></li>
        @empty
            <li class="se-calm">لا محاولات فاشلة</li>
        @endforelse
    </ol>
</section>
