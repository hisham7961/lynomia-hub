@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'مركز التطبيق — ' . $app->name)
@section('content')
{{-- ترويسةٌ بوجه التطبيق: أيقونتُه كما تُرى في المتجر لا سطرَ نصٍّ عنها --}}
<div class="hero">
    <div class="tc-face">
        @if ($app->logo_id)
            <img class="appico" src="{{ route('file.show', $app->logo_id) }}" alt="أيقونة {{ $app->name }}">
        @else
            <span class="appico ph" aria-hidden="true">📱</span>
        @endif
        <div style="min-width:0">
            <h2>{{ $app->name }}
                @if ($app->status)<span class="bdg {{ hub_tone($app->status) }}">{{ $app->status }}</span>@endif
            </h2>
            <div class="sub">
                {{ $app->platform }}{{ $app->ver ? ' · النسخة ' . $app->ver : '' }}{{ $app->build ? ' (' . $app->build . ')' : '' }}
                {{ $app->last_up ? ' · آخر تحديث ' . substr($app->last_up, 0, 10) : '' }}
                @if ($project) · مشروع: <a href="{{ route('m.show', ['projects', $project->id]) }}">{{ $project->name }}</a>@endif
            </div>
        </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        @if (hub_can(auth()->user(), 'apps', 'e'))<a class="btn ghost sm" href="{{ route('m.edit', ['apps', $app->id]) }}">✏️ تعديل</a>@endif
        <a class="btn ghost sm" href="#shots">🖼️ اللقطات</a>
        <a class="btn ghost sm" href="{{ route('m.show', ['apps', $app->id]) }}">📄 كل الحقول</a>
        @include('partials.ask_about', ['module' => 'apps', 'id' => $app->id])
    </div>
</div>

{{-- ما يراه المستخدمُ في المتجر: لقطاتُه ووصفُه — قبل الأرقام والإصدارات --}}
<div class="tc-shop">
<div>
@include('partials.app_gallery')
</div>
<div class="say">

{{-- وصفُ المتجر: نصٌّ يُقرأ بحدوده لا سطرٌ في جدول حقول --}}
<section id="storedesc">
    <h3>وصف المتجر
        @if ($desc['len'] !== null)<span class="bdg {{ $desc['tone'] }}">{{ number_format($desc['len']) }} / {{ number_format($desc['max']) }} حرف</span>@endif
        @if ($desc['text'])
            <button class="btn ghost xs msauto" type="button" data-copydesc
                    data-copy-from="#descbody" data-copied="✓ نُسخ" data-copy-failed="انسخه يدوياً">
                ⧉ نسخ الوصف</button>
        @endif
    </h3>
    @if ($desc['text'])
        <div id="descbody" class="descbody">{!! nl2br(e($desc['text'])) !!}</div>
    @endif
    <div class="sub" style="margin-top:8px">
        {{ $desc['len'] === null ? '' : ($desc['tone'] === 'ok' ? '✅ ' : '⚠️ ') }}{{ $desc['hint'] }}
        @if ($desc['len'] !== null && hub_can(auth()->user(), 'apps', 'e'))
            <a href="{{ route('m.edit', ['apps', $app->id]) }}">تحريره ←</a>
        @endif
    </div>
</section>

{{-- المتاجر والمراجعات والروابط --}}
<section>
    <h3>المتاجر والروابط</h3>
    <div class="crow">
        @if ($app->apple_rev && $app->apple_rev !== '—')<span class="chip">🍎 مراجعة آبل: <span class="bdg {{ hub_tone($app->apple_rev) }}">{{ $app->apple_rev }}</span></span>@endif
        @if ($app->google_rev && $app->google_rev !== '—')<span class="chip">🤖 مراجعة جوجل: <span class="bdg {{ hub_tone($app->google_rev) }}">{{ $app->google_rev }}</span></span>@endif
        @foreach (['play' => '▶ Google Play', 'appstore' => '🍏 App Store', 'huawei' => '📕 AppGallery', 'admin_url' => '🛠 لوحة الإدارة', 'test_url' => '🧪 نسخة الاختبار', 'git' => '🌿 المستودع', 'firebase' => '🔥 Firebase'] as $col => $label)
            @if ($app->{$col})<a class="btn ghost xs" href="{{ hub_safe_url($app->{$col}) }}" target="_blank" rel="noopener">{{ $label }}</a>@endif
        @endforeach
    </div>
</section>

</div>
</div>

{{-- جاهزية النشر: ما ينقص قبل الرفع — ودورةُ مراجعةٍ ضائعة أغلى من فحصٍ هنا --}}
<section class="tc-pad {{ $ready['pct'] === null ? '' : ($ready['tone'] === 'ok' ? 't-ok' : ($ready['tone'] === 'bad' ? 't-bad' : 't-wn')) }}" id="ready">
    @if ($ready['pct'] === null)<header><div><h3>جاهزية النشر</h3><span>من شروطها ما هو {{ FieldMask::TEXT }}، فلا نسبة هنا</span></div></header>
    @else<header><b>{{ $ready['pct'] }}٪</b><div><h3>جاهزية النشر</h3><span>{{ $ready['done'] }}/{{ $ready['need'] }} من الإلزامي</span></div>
        <i aria-hidden="true" style="--w:{{ $ready['pct'] }}%"></i></header>@endif
    @php $rdMiss = collect($ready['items'])->where('ok', false); $rdOk = collect($ready['items'])->where('ok', true); @endphp
    @if ($rdMiss->isNotEmpty())
        <ul>
            @foreach ($rdMiss->sortByDesc('req') as $it)
                <li class="{{ $it['req'] ? 't-bad' : 't-g' }}"><b>{{ $it['label'] }}</b><span class="tc-lamp">{{ $it['req'] ? 'ناقصٌ إلزاميّ' : 'مستحسن' }}</span>
                    <p>{{ $it['why'] }}</p><p>← {{ $it['fix'] }}</p></li>
            @endforeach
        </ul>
    @endif
    @if ($rdOk->isNotEmpty())
        <details><summary>{{ $rdOk->count() }} مكتملة: {{ $rdOk->pluck('label')->take(4)->implode('، ') }}@if ($rdOk->count() > 4)…@endif</summary>
            <dl>@foreach ($rdOk as $it)<div><dt>✓ {{ $it['label'] }}</dt><dd>{{ $it['why'] }}</dd></div>@endforeach</dl></details>
    @endif
</section>

{{-- نسبة الإنجاز الحية --}}
<section class="tc-plain">
    <h3>نسبة الإنجاز @if ($progress && $progress['pct'] !== null){{ $progress['pct'] }}٪@endif <small>خطة العمل ٥٠٪ + المهام ٣٠٪ + الاختبارات ٢٠٪</small></h3>
    @if ($progress && $progress['pct'] !== null)
        {{-- شريطٌ بأوزانه الثلاثة: عرضُ كلِّ حجرةٍ وزنُها، وامتلاؤها إنجازُها --}}
        <div class="tc-mixbar">
            @foreach ([['خطة العمل', $progress['feats']['pct'], $progress['feats']['n'] . ' بند × وزنه', 50], ['المهام', $progress['tasks']['pct'], $progress['tasks']['done'] . '/' . $progress['tasks']['total'] . ' منجزة', 30], ['الاختبارات', $progress['tests']['pct'], $progress['tests']['pass'] . '/' . $progress['tests']['n'] . ' ناجح', 20]] as [$l, $v, $w, $wt])
                <div style="--g:{{ $wt }};--w:{{ $v === null ? 0 : $v }}%" class="{{ $v === null ? 'nil' : '' }}"><i aria-hidden="true"></i><b>{{ $v === null ? '—' : $v . '٪' }}</b><span>{{ $l }}<small>{{ $v === null ? 'لا شيءَ يُقاس بعد' : $w }}</small></span></div>
            @endforeach
        </div>
    @else
        <p class="tc-none">@if (FieldMask::hidden('apps', 'projectId') || \App\Support\Insights\ProjectProgress::hidden())نسبة الإنجاز {{ FieldMask::TEXT }}.@else لا مشروع مرتبط أو لا بنود/مهام بعد — أضف بنوداً في «خطة العمل والمزايا» بمشروع التطبيق لتبدأ النسبة بالتحرك.@endif</p>
    @endif
</section>

{{-- أداء المتجر: التحميلات والتقييم — أَحيٌّ التطبيق أم ميت؟ --}}
@php
    $store = hub_app_store($app);
    $sNum = fn ($v) => $v === null ? '—' : number_format((float) $v, ((float) $v == (int) $v) ? 0 : 1);
    $sSay = fn (string $k, $v) => $store['hidden'][$k] ? FieldMask::TEXT : $v;
@endphp
<section class="tc-traffic">
    <h3>أداء المتجر <small>آخر {{ $store['days'] }} يوماً</small></h3>
    @if (count($store['spark']) > 1)
        <div class="wave"><span>منحنى التحميلات</span><div role="img" aria-label="منحنى التحميلات">@foreach ($store['spark'] as $s)<i title="{{ $s['at']->format('Y-m-d') }} — {{ number_format($s['value']) }}" style="--v:{{ max(6, $s['pct']) }}%"></i>@endforeach</div></div>
    @endif
    <dl>
        <div><dt>التحميلات</dt><dd>{{ $sSay('downloads', $sNum($store['downloads'])) }}</dd></div>
        <div><dt>نمو التحميلات</dt><dd class="{{ ($store['growth']['delta'] ?? 0) < 0 ? 'txt-bad' : '' }}">{{ $sSay('downloads', $store['growth']['delta'] === null ? '—' : (($store['growth']['delta'] >= 0 ? '+' : '') . number_format($store['growth']['delta']))) }}</dd>@if ($store['growth']['pct'] !== null)<small>{{ $store['growth']['pct'] }}٪</small>@endif</div>
        <div><dt>تقييم المتجر</dt><dd class="{{ $store['ratingTone'] === 'bad' ? 'txt-bad' : '' }}">{{ $sSay('rating', $store['rating'] === null ? '—' : number_format($store['rating'], 1)) }}</dd>@if ($store['reviews'] !== null)<small>{{ $sNum($store['reviews']) }} مراجعة</small>@endif</div>
        @unless ($store['hidden']['downloads'] && $store['hidden']['rating'])<div><dt>التغذية</dt><dd class="{{ $store['feed']['tone'] === 'bad' ? 'txt-bad' : '' }}">{{ $store['feed']['label'] }}</dd><small>{{ $store['feed']['at'] ? 'آخر قياس ' . $store['feed']['at']->diffForHumans() : 'لا قياس مسجّل' }}</small></div>@endunless
    </dl>
    @if ($store['rating'] !== null && $store['ratingTone'] === 'bad')
        <p class="t-bad"><span class="tc-lamp">تقييمٌ دون ٣٫٥ يخنق التحميل في المتاجر قبل أي تسويق — عالج المراجعات أولاً.</span></p>
    @endif

    @if (! in_array(true, $store['hidden'], true) && (! $store['has'] || $store['feed']['mode'] === 'none'))
        <details class="tc-note"><summary>{{ $store['feed']['label'] }} — أرقام هذا التطبيق لا تصل من نفسها</summary><p>
            @if ($store['auto']) «مزامنة المتجر تلقائياً» مؤشَّرة لكن لا نقاط تصل بعد. @endif
            دع n8n (أو أي مصدر يقرأ Play Console / App Store Connect) يدفعها إلى
            <span class="mono ltr">POST /api/v1/metrics</span> بمقاييس
            <span class="mono ltr">downloads, rating, reviews</span> —
            التفصيل في <a href="{{ route('integrations.guide') }}">دليل الربط</a>.
            وحتى ذلك، كل حفظٍ للحقول يسجّل نقطةً في السلسلة من نفسه.</p></details>
    @endif
</section>

<div class="tc-git">
    <div class="line">
        <h3>الإصدارات والتحديثات <small>{{ $releasesN }}@if ($releasesN > 30) — معروضٌ منها الأحدثُ@endif</small>
            @if (hub_can(auth()->user(), 'code', 'a'))<a class="btn ghost xs" href="{{ route('m.create', 'code') }}">＋ إصدار جديد</a>@endif</h3>
        @forelse ($releases as $rel)
            <article class="{{ $loop->first ? 'top' : '' }}">
                <header><h3 class="mono ltr">{{ FieldMask::text('code', 'ver', $rel->ver ?: '—') }}</h3>
                    @if ($rel->status)<span class="bdg {{ hub_tone($rel->status) }}">{{ $rel->status }}</span>@endif
                    @if (hub_can(auth()->user(), 'code', 'v'))<a class="btn ghost xs go" href="{{ route('m.show', ['code', $rel->id]) }}">فتح ←</a>@endif</header>
                <p class="by">@if ($rel->date)<span class="mono">{{ substr($rel->date, 0, 10) }}</span>@endif @if ($rel->type)<span>{{ $rel->type }}</span>@endif
                    @php $tg = is_array($rel->tags ?? null) ? $rel->tags : (json_decode($rel->tags ?? '[]', true) ?: []); @endphp
                    @foreach ($tg as $t)<span class="ref">{{ $t }}</span>@endforeach</p>
                @if ($rel->notes)<div class="relnotes">{{ \Illuminate\Support\Str::limit($rel->notes, 220) }}</div>@endif
            </article>
        @empty
            <p class="tc-none">{{ $releasesN === null ? 'الإصدارات محجوبة عن دورك.' : 'لا إصدارات مسجلة — سجّل أول تحديث بمزاياه ورقمه وحالة رفعه.' }}</p>
        @endforelse
    </div>
    <div class="tc-open2">

    {{-- بنود الخطة --}}
    @if ($feats->count())
    <section>
        <h3>أثقل بنود الخطة</h3>
        <table class="mini">
            @foreach ($feats as $f)
                <tr>
                    <td>{{ \Illuminate\Support\Str::limit($f->title, 30) }}
                        @unless (FieldMask::hidden('feats', 'progress'))<div class="pbar sm"><span style="width:{{ min(100, max(0, (int) ($f->progress ?? 0))) }}%"></span></div>@endunless
                        <div class="sub">{{ FieldMask::text('feats', 'type', $f->type) }} · وزن {{ $f->weight ?: 1 }}{{ $f->test && $f->test !== '—' ? ' · اختبار: ' . $f->test : '' }}</div></td>
                    <td class="acts"><b>{{ FieldMask::text('feats', 'progress', (int) ($f->progress ?? 0) . '٪') }}</b></td>
                </tr>
            @endforeach
        </table>
    </section>
    @endif

    {{-- الأعطال والتذاكر --}}
    @if ($issuesN !== null)
    <section>
        <h3>أعطال مفتوحة <span class="bdg {{ $issuesN ? 'bad' : 'ok' }}">{{ $issuesN }}</span></h3>
        <table class="mini">
            @forelse ($issues as $i)
                <tr>
                    <td>@if (hub_can(auth()->user(), 'issues', 'v'))<a href="{{ route('m.show', ['issues', $i->id]) }}">{{ \Illuminate\Support\Str::limit($i->title, 34) }}</a>@else {{ \Illuminate\Support\Str::limit($i->title, 34) }} @endif
                        @if ($i->severity)<div class="sub">{{ $i->severity }}</div>@endif</td>
                    <td class="acts">@if ($i->status)<span class="bdg {{ hub_tone($i->status) }}">{{ $i->status }}</span>@endif</td>
                </tr>
            @empty
                <tr><td class="sub" style="padding:12px;text-align:center">لا أعطال مفتوحة </td></tr>
            @endforelse
        </table>
    </section>
    @endif

    @if ($ticketsN !== null)
    <section>
        <h3>تذاكر مفتوحة <span class="bdg {{ $ticketsN ? 'wn' : 'ok' }}">{{ $ticketsN }}</span></h3>
        <table class="mini">
            @forelse ($tickets as $t)
                <tr>
                    <td>@if (hub_can(auth()->user(), 'tickets', 'v'))<a href="{{ route('m.show', ['tickets', $t->id]) }}">{{ \Illuminate\Support\Str::limit($t->subject, 34) }}</a>@else {{ \Illuminate\Support\Str::limit($t->subject, 34) }} @endif</td>
                    <td class="acts">@if ($t->status)<span class="bdg {{ hub_tone($t->status) }}">{{ $t->status }}</span>@endif</td>
                </tr>
            @empty
                <tr><td class="sub" style="padding:12px;text-align:center">لا تذاكر مفتوحة </td></tr>
            @endforelse
        </table>
    </section>
    @endif
    @if ($veiled)<p class="tc-none">محجوب عن دورك: {{ implode('، ', $veiled) }}.</p>@endif
</div>
</div>
@endsection
