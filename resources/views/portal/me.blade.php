@extends('layouts.app')
@section('title', 'بوابتي — الصندوق الموحد')
@section('content')
@php
    $filter = hub_str(request()->query('k', ''));
    $kinds = collect($inbox)->groupBy('kind')->map->count();
    $shown = $filter !== '' ? collect($inbox)->where('kind', $filter)->values()->all() : $inbox;
    $kindLabels = collect($inbox)->pluck('label', 'kind')->all();
    $kindIcons = collect($inbox)->pluck('icon', 'kind')->all();
@endphp

<div class="pe-me">
    <i aria-hidden="true">{{ mb_substr(auth()->user()->name, 0, 1) }}</i>
    <div><h2>{{ auth()->user()->name }}</h2>
        <p>@if ($emp){{ implode('، ', array_filter([$emp->title ?? '', $emp->dept ?? '', $emp->hired ? 'معيّن منذ ' . substr($emp->hired, 0, 10) : ''])) }}
            @else لا ملف وظيفي مرتبط بحسابك بعد — يضيفه قسم الموارد البشرية @endif</p></div>
    <nav><a class="btn ghost sm" href="{{ route('notifications.index') }}">🔔 إشعاراتي</a>
        <a class="btn ghost sm" href="{{ route('profile.edit') }}">⚙️ حسابي</a></nav>
</div>

{{-- ── أوّل أسبوع (الجولة 1 · F29): دليلُ الأيام الأولى بدل «يوم هادئ» وستةِ أصفار.
     البياناتُ من Staff::firstWeek — استعلاماتٌ خفيفةٌ لا تجري إلا داخل نافذة 14 يوماً،
     وكلُّ رابطٍ يُعرض فقط إن كان بابُه مفتوحاً لدور صاحبه (لا رابطَ يقود إلى 403). ── --}}
@php $fw = \App\Support\Workforce\Staff::firstWeek(auth()->user(), $emp); @endphp
@if ($fw)
    <section class="pe-first">
        {{-- **العدُّ يُحصي ما يُعرض** (الجولة 2 · G19): كان النصّ يَعِد بـ«أربعِ خطوات»
             ثابتاً بينما البطاقةُ تعرض ثلاثاً في الحالة الغالبة (رابطُ دليلِ الموظف
             الجديد لا يظهر إن غابت وثيقتُه، وخطوةُ الفريق تسقط إن كان الدليلُ
             فارغاً) — فأوّلُ ما يقرؤه الموظفُ الجديد في النظام عددٌ لا يصدق. --}}
        @php
            $fwN = count($fw['items']);
            $fwWord = [1 => 'خطوةٌ واحدة', 2 => 'خطوتان', 3 => 'ثلاثُ خطواتٍ',
                       4 => 'أربعُ خطواتٍ', 5 => 'خمسُ خطواتٍ'][$fwN] ?? ($fwN . ' خطواتٍ');
        @endphp
        <header><h3>🌱 أوّل أسبوع؟ خطواتك الأولى هنا</h3>
            <p>أهلاً بك — {{ $fwWord }} تجعل أيامك الأولى واضحة، وتختفي هذه البطاقة وحدها بعد أسبوعين.</p></header>
        <ol>@foreach ($fw['items'] as $it)
            <li class="{{ $it['done'] === true ? 'done' : '' }}"><i aria-hidden="true">{{ $it['icon'] }}</i><span>{{ $it['label'] }}</span>
                @if ($it['done'] === true)<b>تمّ ✓</b>@elseif ($it['url'])<a class="btn ghost xs" href="{{ $it['url'] }}">افتح ↗</a>@endif</li>
        @endforeach</ol>
    </section>
@endif

{{-- ── الصندوق الموحّد: رفوفٌ بالإلحاح، والمتأخرُ أعرضُها ── --}}
<section class="pe-box" aria-label="ينتظر تصرّفي">
    <header><h3>ينتظر تصرّفي @if (count($inbox))<b>{{ count($inbox) }}</b>@endif</h3>
    @if (count($inbox))
        <nav aria-label="تصفية بالنوع">
            <a href="{{ route('portal.me') }}" @if ($filter === '') aria-current="true" @endif>الكل {{ count($inbox) }}</a>
            @foreach ($kinds as $k => $n)<a href="{{ route('portal.me') }}?k={{ $k }}" @if ($filter === $k) aria-current="true" @endif>{{ $kindIcons[$k] ?? '•' }} {{ $kindLabels[$k] ?? $k }} {{ $n }}</a>@endforeach
        </nav>
    @endif</header>
    @if (\App\Support\Access\OneCompany::unpicked())
        <p class="sub">اختر الشركة من الشريط لترى ما ينتظرك فيها. دورُك يعرض شركةً واحدةً في كلِّ مرّة.</p>
    @elseif (count($shown))
    <div class="pe-shelves">
    {{-- وما حُجب موعدُه رفٌّ وحدَه: «بلا موعد» ليست حقيقتَه --}}
    @foreach (collect($shown)->groupBy(fn ($i) => empty($i['veil']) ? $i['bucket'] : 5)->sortKeys() as $bk => $its)
        <section class="{{ 'b' . min(4, $bk) }}"><h4>{{ \App\Support\Collaboration\Inbox::BUCKETS[$bk]['label'] ?? 'موعدُه محجوب عن دورك' }}<b>{{ count($its) }}</b></h4>
        @foreach ($its as $it)
            <article>
                <i aria-hidden="true">{{ $it['icon'] }}</i>
                <div><a href="{{ $it['url'] }}">{{ \Illuminate\Support\Str::limit($it['title'], 78) }}</a>
                    <p><span>{{ $it['label'] }}</span> {{ $it['why'] }}</p>
                    @if ($it['days'] !== null)<b class="{{ $it['days'] < 0 ? 'late' : '' }}">{{ $it['days'] < 0 ? 'متأخر ' . abs($it['days']) . ' يوماً' : ($it['days'] === 0 ? 'يستحق اليوم' : 'بعد ' . $it['days'] . ' يوماً') }}</b>@endif</div>
                @if ($it['act'])
                    {{-- الحسم من هنا: القرار الذي ينتظرك لا يستحق ثلاث شاشات --}}
                    <footer>
                        <form method="POST" action="{{ $it['act']['ok'] }}" data-confirm="اعتماد «{{ $it['title'] }}»؟">@csrf<input type="hidden" name="seen" value="{{ $it['act']['seen'] ?? '' }}"><input type="hidden" name="seen_digest" value="{{ $it['act']['digest'] ?? '' }}"><button class="btn ok sm">✔ اعتماد</button></form>
                        <form method="POST" action="{{ $it['act']['no'] }}" data-confirm="رفض «{{ $it['title'] }}»؟">@csrf<input type="hidden" name="seen" value="{{ $it['act']['seen'] ?? '' }}"><input type="hidden" name="seen_digest" value="{{ $it['act']['digest'] ?? '' }}"><button class="btn ghost sm">✕ رفض</button></form>
                    </footer>
                @endif
            </article>
        @endforeach</section>
    @endforeach
    </div>
    @else
        <div class="empty"><span class="big">🎉</span>
            @if ($filter !== '')
                لا شيء من هذا النوع ينتظرك — <a class="lnk" href="{{ route('portal.me') }}">اعرض الكل</a>
            @else
                صندوقك خالٍ — لا موافقة معلّقة ولا إقرار ولا التزامٌ متأخر.
            @endif
        </div>
    @endif
</section>

@if (count($mine ?? []))
<section class="card" id="my-requests" aria-label="طلباتي المعلّقة">
    <h3>طلباتي المعلّقة</h3>
    @foreach ($mine as $a)
        <div class="vrow">
            <div style="flex:1;min-width:0">@if (in_array((string) $a->id, $mineOpen, true))<a class="lnk" href="{{ route('m.show', ['approvals', $a->id]) }}">{{ $a->title }}</a>@else<b>{{ $a->title }}</b>@endif
                <div class="sub">قدّمتَه {{ $a->created_at?->diffForHumans() }}، {{ isset($mineAt[(string) $a->id]) ? 'الدورُ الآن: ' . $mineAt[(string) $a->id] : 'ينتظر القرار' }}{{ ($at = \App\Support\Platform\Approvals\ApprovalLife::deadline($a)) ? '. تنتهي مهلتُه ' . $at->format('Y-m-d') : '' }}</div></div>
            <form method="POST" action="{{ route('approvals.withdraw', $a->id) }}" data-confirm="سحب «{{ $a->title }}»؟ لن يُحسم ولن يُنفَّذ.">@csrf<button class="btn ghost sm" type="submit">سحب</button></form>
        </div>
    @endforeach
</section>
@endif

<div class="pe-file">@include('portal._hr')
</div>

{{-- ═══ وثائقي (مجلس الخبراء · N-5) ═══
     رادارُ «ينتهي قريباً» يُنذر صاحبَ الشأنِ بإقامتِه ويسوقه إلى هذه الصفحة —
     فكانت وجهةً بلا شيءٍ خلفَها. القسمُ خدمةٌ ذاتيّةٌ كـ«عهدتي»: الارتباطُ
     بالملفِّ هو التفويض، والقاعدةُ قاعدةُ الرادارِ نفسُها فلا ينذر بما تردّه. --}}
@if (count($myDocs ?? []))
<section class="pe-papers" id="mydocs">
    <h3>وثائقي <b>{{ count($myDocs) }}</b></h3>
    <div>
    @foreach ($myDocs as $d)
        <article class="{{ $d['days'] !== null && $d['days'] < 0 ? 'gone' : ($d['days'] !== null && $d['days'] <= 60 ? 'soon' : '') }}">
            <h4>{{ $d['label'] }}</h4>
            @if ($d['doc_no'])<p class="mono">{{ $d['doc_no'] }}</p>@endif
            <p class="sub">{{ \Illuminate\Support\Str::limit($d['name'], 36) }}</p>
            <div class="till">@if ($d['days'] === null)<span class="sub">بلا تاريخ انتهاء</span>
                @else<b>{{ $d['days'] < 0 ? 'انتهت منذ ' . abs($d['days']) . ' يوم' : ($d['days'] === 0 ? 'تنتهي اليوم!' : 'بعد ' . $d['days'] . ' يوم') }}</b><small class="mono">{{ $d['date'] ?? '—' }}</small>@endif</div>
            <footer>@if ($d['infected'])
                {{-- حاجزُ الإصابةِ يُقال قبل النقر لا بعده --}}
                <span class="bdg bad" title="وُسم مصاباً بفحص الفيروسات">⛔ محجوب</span>
            @else
                <a class="btn ghost xs" href="{{ route('portal.doc.view', $d['id']) }}" target="_blank" rel="noopener">👁 معاينة</a>
                <a class="btn ghost xs" href="{{ route('portal.doc.dl', $d['id']) }}">⬇ تحميل</a>
            @endif</footer>
        </article>
    @endforeach
    </div>
    <p class="sub">تجديدُ وثائقك مسؤوليّتُك، ورفعُ البديلِ يمرّ بالموارد البشريّة.</p>
</section>
@endif

@endsection
