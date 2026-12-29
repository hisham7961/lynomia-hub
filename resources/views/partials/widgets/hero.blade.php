{{-- صدرُ اللوحة: قطعةٌ سوداء تُمسكها قطعتان. العملُ الذي ينتظرك من مصدره إلى موعده، وكلُّه من «بوابتي».
     $inbox = مخرجاتُ ودجة inbox · $flows = مخرجاتُ ودجة flows أو null --}}
@php
    $wv = collect($inbox['weave'] ?? []);
    $from = $wv->take(6)->map(fn ($v, $k) => ['name' => \Illuminate\Support\Str::limit($k, 17), 'v' => [(int) ($v[0] ?? 0), (int) ($v[1] ?? 0), (int) ($v[2] ?? 0), (int) ($v[3] ?? 0)]])->values();
    if ($wv->count() > 6) {
        $rest = $wv->skip(6);
        $from->push(['name' => 'غيرها', 'v' => array_map(fn ($b) => (int) $rest->sum(fn ($v) => $v[$b] ?? 0), [0, 1, 2, 3])]);
    }
    $to = [['name' => 'متأخر', 'hue' => 'coral'], ['name' => 'اليوم', 'hue' => 'amber'], ['name' => 'هذا الأسبوع', 'hue' => 'aqua'], ['name' => 'بعد ذلك', 'hue' => 'azure']];
    // طرفٌ بلا عمل لا يُرسم
    $live = collect($to)->keys()->filter(fn ($k) => $from->sum(fn ($f) => $f['v'][$k]) > 0)->values();
    $weave = ['from' => $from->map(fn ($f) => ['name' => $f['name'], 'v' => $live->map(fn ($k) => $f['v'][$k])->all()])->all(), 'to' => $live->map(fn ($k) => $to[$k])->all()];
    $late = (int) ($inbox['late'] ?? 0); $today = (int) ($inbox['today'] ?? 0);
@endphp
@if ($from->isNotEmpty())
<div class="uxgrip">
    <ux-piece class="lead" cuts="te:150,146">
        <h3 class="uxh">ما ينتظرك، من مصدره إلى موعده</h3>
        <div class="uxpair uxlead"><span class="uxn">{{ $inbox['total'] }}</span><span class="uxs">بنداً من {{ $wv->count() }} مصادر</span></div>
        <ux-weave class="uxweave" role="img" aria-label="{{ $from->map(fn ($f) => $f['name'] . ' ' . array_sum($f['v']))->implode('، ') }}" data-pick-url="{{ route('portal.me') }}" data="{{ json_encode($weave, JSON_UNESCAPED_UNICODE) }}"></ux-weave>
    </ux-piece>
    <div class="uxgcol">
        <ux-piece class="block {{ $late + $today ? 'uxnow' : 'h-teal' }}" cuts="te:60,60">
            <a class="way" href="{{ route('portal.me') }}" aria-label="افتح بوابتي">↖</a>
            <h3 class="uxh">{{ $late + $today ? 'لا يحتمل التأجيل' : 'لا شيء متأخر' }}</h3>
            <span class="uxn">{{ $late + $today }}</span>
            <span class="uxs">{{ $late }} متأخر، {{ $today }} اليوم، من أصل {{ $inbox['total'] }}</span>
        </ux-piece>
        @if (! empty($flows['total']))
            <ux-piece class="block h-violet" cuts="te:60,60">
                <a class="way" href="{{ route('flows.index') }}" aria-label="افتح المسارات">↖</a>
                <h3 class="uxh">الأتمتة في ١٤ يوماً</h3>
                <div class="uxpair"><span class="uxn">{{ number_format($flows['total']) }}</span><span class="uxs">{{ $flows['failed'] ? 'تعثّر منها ' . $flows['failed'] : 'بلا تعثّر' }}</span></div>
                <ux-posts class="uxposts" data="{{ json_encode(['items' => collect($flows['labels'])->values()->map(fn ($l, $i) => ['n' => (string) $l, 'v' => (int) $flows['ok'][$i] + (int) $flows['bad'][$i]])->all(), 'now' => count($flows['labels']) - 1, 'unit' => 'تشغيل'], JSON_UNESCAPED_UNICODE) }}"></ux-posts>
            </ux-piece>
        @endif
    </div>
</div>
@endif
