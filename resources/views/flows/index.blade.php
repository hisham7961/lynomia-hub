@extends('layouts.app')
@section('title', 'باني مسارات العمل')
@section('content')
<div class="hero">
    <div>
        <h2>🪄 مسارات العمل</h2>
        <div class="sub">
            عندما يحدث كذا، افعل كذا. <b>{{ $onCount }}</b> مفعّل من <b>{{ $total }}</b> مسار.
        </div>
    </div>
    <a class="btn p sm" href="#builder">＋ مسار جديد</a>
</div>

{{-- الآن: نبضُ أسبوعين، وما تعثّر وأين توقّف --}}
<div class="tc-now">
    <section>
        <h3>التشغيل خلال ١٤ يوماً</h3>
        @if ($daily['total'])
            @include('lds.chart', ['type' => 'bar', 'height' => 170, 'title' => 'تشغيل المسارات يومياً', 'labels' => $daily['labels'],
                'series' => [['name' => 'نجح', 'data' => $daily['ok'], 'color' => 'var(--c1)'], ['name' => 'تعثّر', 'data' => $daily['bad'], 'color' => 'var(--c4)']]])
        @else
            @include('partials.empty', ['text' => 'لم يعمل أي مسار في آخر ١٤ يوماً. يظهر أول تشغيل هنا فور وقوعه.'])
        @endif
    </section>
    <section class="tc-stuck">
        <h3>مسارات تعثّرت @if ($daily['failed'])<span class="bdg bad">{{ $daily['failed'] }}</span>@endif</h3>
        @forelse ($failures as $fr)
            <a href="{{ route('flows.runs', $fr->flow_id) }}">
                <span class="tc-dots" role="img" aria-label="{{ \App\Support\Platform\FlowMonitor::LABELS[$fr->status] ?? $fr->status }}">@foreach ((array) $fr->steps as $st)<i class="{{ $st['ok'] ? 'ok' : 'bad' }}"></i>@endforeach</span>
                <span><b>{{ $names[$fr->flow_id] ?? 'مسار محذوف' }}</b><small>{{ \App\Support\Platform\FlowMonitor::LABELS[$fr->status] ?? $fr->status }}، {{ $fr->created_at?->diffForHumans() }}</small><small>{{ \Illuminate\Support\Str::limit(collect($fr->steps)->firstWhere('ok', false)['error'] ?? '', 80) }}</small></span>
            </a>
        @empty
            @include('partials.empty', ['text' => 'لا تعثّر مسجَّلاً.', 'art' => 'clear'])
        @endforelse
    </section>
</div>

<form method="GET" class="tc-sift">
    <input class="inp" name="q" value="{{ $q }}" aria-label="بحث في المسارات" placeholder="ابحث باسم المسار أو الوحدة أو الحالة">
    <select class="inp" name="only" aria-label="الحالة">
        <option value="">الكل</option>
        <option value="on" @selected($only === 'on')>المفعّلة فقط</option>
        <option value="off" @selected($only === 'off')>المعطّلة فقط</option>
    </select>
    <select class="inp" name="g" aria-label="المجموعة">
        <option value="">كل المجموعات</option>
        @foreach (array_keys($coverage) as $gname)<option value="{{ $gname }}" @selected($group === $gname)>{{ $gname }}</option>@endforeach
    </select>
    <button class="btn sm">تصفية</button>
    @if ($q !== '' || $only !== '' || $group !== '')<a class="btn ghost sm" href="{{ route('flows.index') }}">مسح</a>@endif
</form>

{{-- كلُّ مجموعةٍ خطّ، وكلُّ مسارٍ محطةٌ عليه تُفتح فتظهر مراحلُه موصولة --}}
@php $fsOpen = $grouped->flatten(1)->sortByDesc(fn ($f) => [$f->enabled ? 1 : 0, (string) $f->last_run_at])->first()?->id; $fsIc = ['notify' => '🔔', 'tg' => '📨', 'mail' => '✉️', 'task' => '✅', 'set' => '✏️', 'digital' => '🤖']; $fsHue = ['petrol', 'aqua', 'azure', 'orchid', 'teal', 'amber', 'sky', 'violet']; @endphp
@forelse ($grouped as $gname => $items)
    <section class="tc-line {{ 'h-' . $fsHue[abs(crc32((string) $gname)) % 8] }}">
        <h3><i aria-hidden="true">{{ $coverage[$gname]['icon'] ?? '🗂' }}</i>{{ $gname }} <small>{{ $items->where('enabled', true)->count() }} مفعّل من {{ $items->count() }}</small></h3>
        @foreach ($items as $f)
            @php $rr = $recent[$f->id] ?? collect(); @endphp
            <details class="{{ $f->enabled ? '' : 'off' }}" @if ($fsOpen === $f->id) open @endif>
                <summary>
                    <span class="nm"><b>{{ $f->name }}</b><small>{{ hub_mod($f->module)['label'] ?? $f->module }}، {{ $f->enabled ? 'مفعّل' : 'معطّل' }}</small></span>
                    <span class="mini" aria-hidden="true"><i>⚡</i>@if ($f->cond_field)<i class="q">🔀</i>@endif @foreach ((array) $f->actions as $a)<i class="d">{{ $fsIc[$a['type'] ?? ''] ?? '▶️' }}</i>@endforeach</span>
                    <span class="rn">@if ($rr->isNotEmpty())<span class="runs" role="img" aria-label="آخر {{ $rr->count() }} تشغيلاً: {{ $rr->where('status', 'ok')->count() }} نجح">@foreach ($rr as $x)<i class="{{ $x->status }}"></i>@endforeach</span>@endif
                        <small>{{ number_format((int) $f->runs) }} تشغيل@if ($f->last_run_at)، {{ $f->last_run_at->diffForHumans() }}@endif</small></span>
                </summary>
                @include('flows._track', ['flow' => $f, 'mark' => []])
                <footer>
                    <form class="inline" method="POST" action="{{ route('flows.toggle', $f->id) }}">@csrf<button class="btn {{ $f->enabled ? '' : 'p' }} xs">{{ $f->enabled ? 'تعطيل' : 'تفعيل' }}</button></form>
                    <a class="btn ghost xs" href="{{ route('flows.edit', $f->id) }}" title="عدّل المسار مع حفظ عدّاد تشغيلاته">✏️ تعديل</a>
                    <a class="btn ghost xs" href="{{ route('flows.sandbox', $f->id) }}" title="جرّب المسار على سجل حقيقي بلا تنفيذ">🧪 تجربة</a>
                    <a class="btn ghost xs" href="{{ route('flows.runs', $f->id) }}">🧾 السجل</a>
                    <form class="inline" method="POST" action="{{ route('flows.duplicate', $f->id) }}">@csrf<button class="btn ghost xs" title="انسخه معطّلاً لبناء متغيّر منه">📑 نسخ</button></form>
                    <form class="inline" method="POST" action="{{ route('flows.destroy', $f->id) }}" data-confirm="حذف المسار؟">@csrf @method('DELETE')<button class="btn ghost xs txt-bad">حذف</button></form>
                </footer>
            </details>
        @endforeach
    </section>
@empty
    <div class="empty"><span class="big">🪄</span>{{ $total ? 'لا مسار يطابق التصفية. امسح الفلاتر أو غيّر البحث.' : 'لا مسارات بعد. شغّل hub:flows-starter أو ابنِ أول مسار بالأسفل.' }}</div>
@endforelse

{{-- التغطية: أي جانبٍ محروس وأيّه مكشوف --}}
<details class="esg-panel">
    <summary>🗺️ تغطية النظام <span class="sub">أيُّ وحدةٍ لها مسارٌ وأيُّها بلا</span></summary>
    <div class="esg-pbody">
    <div class="tc-cover">
        @foreach ($coverage as $gname => $c)
            @php $cAll = count($c['has']) + count($c['missing']); @endphp
            <section>
                <header><b>{{ $c['icon'] }} {{ $gname }}</b><small>{{ count($c['has']) }} من {{ $cAll }} لها مسار</small></header>
                <span class="tc-cells" aria-hidden="true">@foreach ($c['has'] as $m)<i class="on"></i>@endforeach @foreach ($c['missing'] as $m)<i></i>@endforeach</span>
                <p>@if ($c['missing'])بلا مسار: {{ collect($c['missing'])->map(fn ($m) => hub_mod($m)['label'] ?? $m)->take(6)->implode('، ') }}@if (count($c['missing']) > 6) و{{ count($c['missing']) - 6 }} غيرها@endif @elseكل وحداتها مغطّاة @endif</p>
                @if (count($c['has']))
                    <footer>@foreach (['on' => 'فعّل الكل', 'off' => 'عطّل الكل'] as $do => $dl)<form class="inline" method="POST" action="{{ route('flows.bulk') }}">@csrf<input type="hidden" name="g" value="{{ $gname }}"><input type="hidden" name="do" value="{{ $do }}"><button class="btn ghost xs">{{ $dl }}</button></form>@endforeach</footer>
                @endif
            </section>
        @endforeach
    </div>
</div>
</details>

{{-- الباني --}}
<div class="tc-build" id="builder">
    <h3>＋ مسار جديد</h3>
    <form method="GET" class="tc-pickmod">
        <select class="inp" name="m" aria-label="الوحدة" data-submit-on-change>
            <option value="">— اختر الوحدة أولاً —</option>
            @foreach (hub_modules() as $mk => $md)<option value="{{ $mk }}" @selected($module === $mk)>{{ $md['label'] }}</option>@endforeach
        </select>
        <noscript><button class="btn sm">اختيار</button></noscript>
    </form>

    @if ($def)
        @include('flows._form')
    @endif
</div>
<script src="{{ asset('js/pages-tech.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
