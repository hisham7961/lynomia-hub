@php $cnBar = fn ($v, $all) => max(2, round((float) $v / max(1, (float) collect($all)->max()) * 100)); @endphp
<h3 class="secttl">🔎 الموارد</h3>
<div class="tc-eat">
    <section class="h-graphite"><h4>من يستهلك القرص؟</h4>
        @forelse ($consumers['disk'] as $d)
            <div style="--w:{{ $cnBar($d['size'], array_column($consumers['disk'], 'size')) }}%"><b>{{ $d['label'] }}</b><em>{{ $fmt($d['size']) }}</em><small class="mono ltr">{{ $d['path'] }} · {{ number_format($d['files']) }} ملفاً</small></div>
        @empty<p>لا مجلدات تخزين بعد.</p>@endforelse
        @if (count($consumers['disk']))<p>النسخ القديمة وسجلات النظام أكثر ما يملأ القرص صامتاً.</p>@endif
    </section>
    <section class="h-petrol"><h4>القاعدة <small>أثقل {{ count($consumers['tables']) }} جدولاً صراحةً</small></h4>
        @foreach ($consumers['tables'] as $t)
            <div style="--w:{{ $cnBar($t['n'], array_column($consumers['tables'], 'n')) }}%"><b>{{ $t['label'] }}@if (! empty($t['platform'])) <span class="bdg g">منصة</span>@endif</b><em>{{ number_format($t['n']) }} صف@if (! empty($t['size']))، {{ $fmt($t['size']) }}@endif</em><small class="mono ltr">{{ $t['table'] }}</small></div>
        @endforeach
    </section>
    <section class="h-amber"><h4>الوقت <small>أبطأ {{ count($consumers['slow']) }} مساراً (٧ أيام)</small></h4>
        @forelse ($consumers['slow'] as $s)
            <div style="--w:{{ $cnBar($s['hits'], array_column($consumers['slow'], 'hits')) }}%"><b class="mono ltr">{{ \Illuminate\Support\Str::limit($s['url'] ?: '—', 64) }}</b><em>{{ $s['hits'] }}×</em><small>{{ \Illuminate\Support\Str::limit((string) $s['sample'], 60) }}</small></div>
        @empty<p>✅ لا طلبات تجاوزت الثانية خلال ٧ أيام.</p>@endforelse
        @if (count($consumers['slow']))<p><a href="{{ route('errors.index', ['k' => 'slow']) }}">كل الطلبات البطيئة ←</a></p>@endif
    </section>
    <section class="h-teal"><h4>الصفحات <small>أعلى {{ count($consumers['busy']) }} صفحات (٧ أيام)</small></h4>
        @forelse ($consumers['busy'] as $b)
            <div style="--w:{{ $cnBar($b['hits'], array_column($consumers['busy'], 'hits')) }}%"><b class="mono ltr">{{ \Illuminate\Support\Str::limit($b['path'], 56) }}</b><em>{{ number_format($b['hits']) }}</em><small>{{ $b['users'] }} مستخدم</small></div>
        @empty<p>لا زيارات مسجلة خلال ٧ أيام.</p>@endforelse
    </section>
</div>
