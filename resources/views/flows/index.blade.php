@extends('layouts.app')
@section('title', 'باني مسارات العمل')
@section('content')
<div class="hero">
    <div>
        <h2>🪄 مسارات العمل</h2>
        <div class="sub">
            «عندما يحدث كذا ← افعل كذا» — بلا كود.
            <b>{{ $onCount }}</b> مفعّل من <b>{{ $total }}</b> مسار.
            القوالب: {{ '{' }}مفتاح_الحقل{{ '}' }} و{{ '{' }}_display{{ '}' }} و{{ '{' }}_module{{ '}' }} و{{ '{' }}_by{{ '}' }}
        </div>
    </div>
    <a class="btn p sm" href="#builder">＋ مسار جديد</a>
</div>

{{-- المراقبة: ماذا عمل وماذا تعثّر — من سجلّ التشغيل لا من عدّاد النجاح --}}
<div class="grid2" style="margin-bottom:16px">
    <div class="card" style="margin:0">
        <h3>📈 التشغيل — ١٤ يوماً</h3>
        @if ($daily['total'])
            @include('lds.chart', ['type' => 'bar', 'height' => 170, 'title' => 'تشغيل المسارات يومياً', 'labels' => $daily['labels'],
                'series' => [['name' => 'نجح', 'data' => $daily['ok'], 'color' => 'var(--c1)'], ['name' => 'تعثّر', 'data' => $daily['bad'], 'color' => 'var(--c4)']]])
        @else
            @include('partials.empty', ['text' => 'لم يعمل أي مسار في آخر ١٤ يوماً — يظهر أول تشغيل هنا فور وقوعه.'])
        @endif
    </div>
    <div class="card" style="margin:0">
        <h3>🩺 مسارات تعثّرت @if ($daily['failed'])<span class="bdg bad">{{ $daily['failed'] }}</span>@endif</h3>
        @forelse ($failures as $fr)
            <a class="palitem" href="{{ route('flows.runs', $fr->flow_id) }}">
                <span class="bdg {{ $fr->status === 'failed' ? 'bad' : 'wn' }}">{{ \App\Support\Platform\FlowMonitor::LABELS[$fr->status] ?? $fr->status }}</span>
                <span style="flex:1;min-width:0"><b>{{ $names[$fr->flow_id] ?? 'مسار محذوف' }}</b><span class="sub" style="display:block">{{ \Illuminate\Support\Str::limit(collect($fr->steps)->firstWhere('ok', false)['error'] ?? '', 80) }}</span></span>
                <span class="sub">{{ $fr->created_at?->diffForHumans() }}</span>
            </a>
        @empty
            @include('partials.empty', ['text' => 'لا تعثّر مسجَّلاً.', 'art' => 'clear'])
        @endforelse
    </div>
</div>

{{-- بحث وفلترة --}}
<div class="card">
    <form method="GET" class="crow">
        <input class="inp" name="q" value="{{ $q }}" aria-label="بحث في المسارات" placeholder="ابحث باسم المسار أو الوحدة أو الحالة" style="max-width:280px">
        <select class="inp" name="only" aria-label="الحالة" style="max-width:160px">
            <option value="">الكل</option>
            <option value="on" @selected($only === 'on')>المفعّلة فقط</option>
            <option value="off" @selected($only === 'off')>المعطّلة فقط</option>
        </select>
        <select class="inp" name="g" aria-label="المجموعة" style="max-width:200px">
            <option value="">كل المجموعات</option>
            @foreach (array_keys($coverage) as $gname)
                <option value="{{ $gname }}" @selected($group === $gname)>{{ $gname }}</option>
            @endforeach
        </select>
        <button class="btn sm">تصفية</button>
        @if ($q !== '' || $only !== '' || $group !== '')
            <a class="btn ghost sm" href="{{ route('flows.index') }}">مسح</a>
        @endif
    </form>
</div>

{{-- المسارات مجمّعة: كلُّ مسارٍ خريطةٌ تُقرأ بنظرة --}}
@forelse ($grouped as $gname => $items)
    <h3 class="secttl">{{ $coverage[$gname]['icon'] ?? '🗂' }} {{ $gname }} <span class="sub">({{ $items->count() }})</span></h3>
    @foreach ($items as $f)
        <article class="flowcard">
            <header>
                <b>{{ $f->name }}</b>
                @if ($f->enabled)<span class="bdg ok">مفعّل</span>@else<span class="bdg g">معطل</span>@endif
                <span class="spacer"></span>
                @php $rr = $recent[$f->id] ?? collect(); @endphp
                @if ($rr->isNotEmpty())
                    <a href="{{ route('flows.runs', $f->id) }}" title="آخر {{ $rr->count() }} تشغيلاً — الأحدث في النهاية"><span class="runs" role="img" aria-label="آخر {{ $rr->count() }} تشغيلاً: {{ $rr->where('status', 'ok')->count() }} نجح">@foreach ($rr as $x)<i class="{{ $x->status }}"></i>@endforeach</span></a>
                @endif
                <span class="sub">{{ number_format((int) $f->runs) }} تشغيل@if ($f->last_run_at) · {{ $f->last_run_at->diffForHumans() }}@endif</span>
            </header>
            @include('lds.flowmap', ['flow' => $f])
            <footer>
                <form class="inline" method="POST" action="{{ route('flows.toggle', $f->id) }}">@csrf<button class="btn {{ $f->enabled ? '' : 'p' }} xs">{{ $f->enabled ? 'تعطيل' : 'تفعيل' }}</button></form>
                <a class="btn ghost xs" href="{{ route('flows.edit', $f->id) }}" title="عدّل المسار مع حفظ عدّاد تشغيلاته">✏️ تعديل</a>
                <a class="btn ghost xs" href="{{ route('flows.sandbox', $f->id) }}" title="جرّب المسار على سجل حقيقي بلا تنفيذ">🧪 تجربة</a>
                <a class="btn ghost xs" href="{{ route('flows.runs', $f->id) }}">🧾 السجل</a>
                <form class="inline" method="POST" action="{{ route('flows.duplicate', $f->id) }}">@csrf<button class="btn ghost xs" title="انسخه معطّلاً لبناء متغيّر منه">📑 نسخ</button></form>
                <form class="inline" method="POST" action="{{ route('flows.destroy', $f->id) }}" data-confirm="حذف المسار؟">@csrf @method('DELETE')<button class="btn ghost xs" style="color:var(--bad)">حذف</button></form>
            </footer>
        </article>
    @endforeach
@empty
    <div class="card"><div class="empty"><span class="big">🪄</span>
        {{ $total ? 'لا مسار يطابق التصفية — امسح الفلاتر أو غيّر البحث' : 'لا مسارات بعد — شغّل hub:flows-starter أو ابنِ أول مسار بالأسفل' }}
    </div></div>
@endforelse

{{-- التغطية: أي جانبٍ محروس وأيّه مكشوف --}}
<details class="esg-panel">
    <summary>🗺️ تغطية النظام <span class="sub">أيُّ وحدةٍ لها مسارٌ وأيُّها بلا</span></summary>
    <div class="esg-pbody">
    <div class="sub" style="margin-bottom:8px">الوحدات التي لها مسارٌ واحد على الأقل — وما لا مسار له.</div>
    <div class="tblwrap"><table class="tbl">
        <thead><tr><th>المجموعة</th><th>مغطّاة</th><th>بلا مسار</th><th class="acts">تفعيل جماعي</th></tr></thead>
        <tbody>
        @foreach ($coverage as $gname => $c)
            <tr>
                <td><b>{{ $c['icon'] }} {{ $gname }}</b></td>
                <td><span class="bdg ok">{{ count($c['has']) }}</span></td>
                <td>
                    @if ($c['missing'])
                        <span class="bdg wn">{{ count($c['missing']) }}</span>
                        <div class="sub">{{ collect($c['missing'])->map(fn ($m) => hub_mod($m)['label'] ?? $m)->take(6)->implode('، ') }}@if (count($c['missing']) > 6) …@endif</div>
                    @else
                        <span class="sub">لا شيء ✓</span>
                    @endif
                </td>
                <td class="acts">
                    @if (count($c['has']))
                        <form class="inline" method="POST" action="{{ route('flows.bulk') }}">@csrf
                            <input type="hidden" name="g" value="{{ $gname }}"><input type="hidden" name="do" value="on">
                            <button class="btn ghost xs">فعّل الكل</button></form>
                        <form class="inline" method="POST" action="{{ route('flows.bulk') }}">@csrf
                            <input type="hidden" name="g" value="{{ $gname }}"><input type="hidden" name="do" value="off">
                            <button class="btn ghost xs">عطّل الكل</button></form>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
</div>
</details>

{{-- الباني --}}
<div class="card" style="max-width:760px" id="builder">
    <h3>＋ مسار جديد</h3>
    <form method="GET" class="crow" style="margin-bottom:12px">
        <select class="inp" name="m" aria-label="الوحدة" data-submit-on-change style="max-width:280px">
            <option value="">— اختر الوحدة أولاً —</option>
            @foreach (hub_modules() as $mk => $md)<option value="{{ $mk }}" @selected($module === $mk)>{{ $md['label'] }}</option>@endforeach
        </select>
        <noscript><button class="btn sm">اختيار</button></noscript>
    </form>

    @if ($def)
        @include('flows._form')
    @endif
</div>
@endsection
