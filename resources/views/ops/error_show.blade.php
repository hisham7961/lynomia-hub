@extends('layouts.app')
@section('title', 'خطأ — ' . \Illuminate\Support\Str::limit($e->message, 40))
@section('content')
@php
    $kindLabel = \App\Support\Ops\ErrorTaxonomy::KINDS[$e->kind] ?? $e->kind;
    $kindTone = in_array($e->kind, ['slow', 'app'], true) ? 'wn' : ($e->kind === 'js' ? 'g' : 'bad');
    $onPhone = $e->kind === 'app';
    $taskId = ($e->meta['task_id'] ?? null);
    $lifecycle = hub_has_col('error_events', 'ignored_reason');   // (WP-3.3) قبل الترحيل تبقى الأزرار الثلاثة القديمة
@endphp
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل">
            <a href="{{ route('errors.index') }}">مركز الأخطاء</a><span aria-hidden="true">‹</span><b>تفاصيل الخطأ</b>
        </nav>
        <h2>🐞 {{ $kindLabel }}</h2>
        <div class="sub">
            @php $stLbl = \App\Support\Platform\IssueState::label($e->status); @endphp
            <span class="bdg {{ $stLbl === 'محلول' ? 'ok' : ($stLbl === 'جديد' ? 'bad' : ($stLbl === 'متجاهَل' ? 'g' : 'wn')) }}">{{ $stLbl }}</span>
            تكرّر <b>{{ number_format($e->count) }}</b> مرة ·
            أول ظهور {{ $e->first_seen?->diffForHumans() }} · آخر ظهور {{ $e->last_seen?->diffForHumans() }}
        </div>
    </div>
    <a class="btn ghost sm" href="{{ route('errors.index') }}">← القائمة</a>
</div>

{{-- ما هو: الرسالة كاملةً بلا بتر، وتحتها هويةُ الوقوع --}}
<section class="tc-crash {{ $stLbl === 'محلول' ? 't-ok' : ($kindTone === 'bad' ? 't-bad' : 't-wn') }}">
    <h3 class="vh">ما هو الخطأ؟</h3>
    <pre class="mono ltr">{{ $e->message }}</pre>
    <dl>
        <div><dt>الملف والسطر</dt><dd class="mono ltr">{{ $relPath ? $relPath . ($e->line ? ':' . $e->line : '') : '— غير مسجَّل —' }}</dd></div>
        <div><dt>الرابط</dt><dd class="mono ltr">{{ $e->method ? $e->method . ' ' : '' }}{{ $e->url ?: ($onPhone ? '— (في التطبيق على الجهاز) —' : '— (أمر طرفية أو مجدول) —') }}</dd></div>
        <div><dt>المستخدم المتأثر</dt><dd>{{ $e->user_id ? ($users[$e->user_id] ?? 'مستخدم محذوف') : ($onPhone ? 'لا يُنسب إلى أحد' : 'زائر / نظام') }}</dd></div>
        <div><dt>معرّف الطلب</dt><dd class="mono ltr">{{ $e->request_id ?: '—' }}</dd></div>
        @if (isset($e->category))
            <div><dt>الصنف والشدّة</dt><dd>{{ \App\Support\Ops\ErrorTaxonomy::LABELS[$e->category] ?? ($e->category ?: '—') }} · <b>{{ \App\Support\Ops\ErrorTaxonomy::LABELS[$e->severity] ?? ($e->severity ?: '—') }}</b> <small>({{ $e->category ?: '—' }} / {{ $e->severity ?: '—' }})</small></dd></div>
            <div><dt>{{ $onPhone ? 'نسخة التطبيق والبيئة' : 'الإصدار والبيئة' }}</dt><dd class="mono ltr">{{ $e->release ?: '—' }} · {{ $e->env ?: '—' }}</dd></div>
            <div><dt>{{ $onPhone ? 'الشاشة' : 'المسار' }}</dt><dd class="mono ltr">{{ $e->route ?: '—' }}</dd></div>
            <div><dt>مستخدمون متأثرون</dt><dd>{{ (int) $e->users }}@if ((int) $e->users >= 50) <small>(٥٠ فأكثر — عدٌّ تقريبيّ)</small>@endif</dd></div>
        @endif
    </dl>
</section>

{{-- (المرحلة ٥) مساعدُ التطوير — يظهر حين يكون جاهزاً فقط، والنقرُ لا يكتب شيئاً --}}
@if (\App\Support\Ai\Dev\ErrorTriage::ready(auth()->user()))
    <form method="POST" action="{{ route('errors.explain', $e->id) }}" class="tc-ask" data-dev-explain-form>@csrf
        <button class="btn sm">🧑‍💻 اشرح هذا الخطأ واقترح إصلاحاً</button>
        <span class="sub">نداءٌ محكومٌ للذكاء — المقتطفُ والرسالةُ منقّحان، ولا يُحفظ شيء.</span>
    </form>
@endif


<div class="tc-case">
<ol class="tc-path">
    {{-- (WP-3.4) الفتات الآمنة: تنقّل المستخدم المتأثر **وحدَه** قبل لحظة الوقوع،
         وقيود التدقيق **بنفس معرّف الطلب** — من الملتقط القائم، لا التقاطَ جديداً. --}}
    <li class="{{ $visits->isEmpty() && $reqAudits->isEmpty() ? 't-g' : 't-ok' }}">
        <h3>ماذا جرى قبله</h3>
        @if ($visits->isEmpty() && $reqAudits->isEmpty())
            <p class="tc-none">{{ $onPhone ? 'التطبيق لا يسجّل ما فُتح فيه قبل العطل.' : 'لا فتات لهذا الخطأ: لا مستخدمَ معروفاً لوقوعه ولا قيودَ تدقيقٍ بمعرّف طلبه.' }}</p>
        @endif
        @if ($visits->isNotEmpty())
            <p class="sub">تنقّل {{ $users[$crumbUser] ?? 'مستخدم محذوف' }} قبل الوقوع (الأحدث أولاً):</p>
            <ul class="hops">
                @foreach ($visits as $v)
                    <li><time class="mono ltr" datetime="{{ $v->at }}">{{ \Illuminate\Support\Carbon::parse($v->at)->format('Y-m-d H:i:s') }}</time><bdi class="mono ltr">{{ $v->path }}</bdi>@if ($v->route)<small>{{ $v->route }}</small>@endif</li>
                @endforeach
            </ul>
        @endif
        @if ($reqAudits->isNotEmpty())
            <p class="sub">قيود التدقيق بنفس معرّف الطلب <bdi class="mono ltr">{{ $crumbRid }}</bdi>:</p>
            <ul class="hops">
                @foreach ($reqAudits as $a)
                    <li><time class="mono ltr" datetime="{{ $a->created_at }}">{{ \Illuminate\Support\Carbon::parse($a->created_at)->format('Y-m-d H:i:s') }}</time><span>{{ $a->action }}@if ($a->name) — {{ \App\Support\Platform\Redactor::text($a->name) }}@endif</span>@if ($a->user_id)<small>{{ $users[$a->user_id] ?? 'مستخدم محذوف' }}</small>@endif</li>
                @endforeach
            </ul>
        @endif
    </li>

    {{-- أين: المقتطف عند السطر --}}
    <li class="t-bad hit">
        <h3>هنا وقع</h3>
        @if ($snippet)
            <p class="sub">الشيفرة عند موضع الخطأ:</p>
            <pre class="tc-code">@foreach ($snippet as $sn)<div class="{{ $sn['hot'] ? 'hot' : '' }}"><span>{{ $sn['n'] }}</span>{{ $sn['code'] }}</div>@endforeach</pre>
        @elseif ($onPhone && $e->file)
            <p class="tc-none">الموضع في شيفرة التطبيق، ولا نسخة منها على الخادم.</p>
        @elseif ($e->file)
            <p class="tc-none">تعذّرت قراءة الملف لعرض المقتطف (قد يكون خارج المشروع أو غير قابل للقراءة).</p>
        @else
            <p class="tc-none">بلا موضعٍ في الشيفرة — الخطأ لم يحمل ملفاً ولا سطراً.</p>
        @endif
        @if ($e->trace)
            <details class="trace"><summary>أثر النداء (Stack trace)</summary><pre class="tc-code">{{ $e->trace }}</pre></details>
        @endif
    </li>

    {{-- ما قاله نظامُ الجهاز عن الإغلاق: للجهاز لا لمن أرسله --}}
    @if ($crashes->isNotEmpty())
    <li class="t-wn"><h3>على أيِّ جهازٍ أُغلق <small>آخرُ ما وصل، كما قاله نظامُه بعد إعادة الفتح. ومن أرسل ليس بالضرورة من كان يستعمله</small></h3>
        <div class="tblwrap"><table class="tbl"><thead><tr><th scope="col">وقع</th><th scope="col">الجهاز</th><th scope="col">نسخة التطبيق</th><th scope="col">ماذا جرى</th></tr></thead>
        <tbody>@foreach ($crashes as $c)<tr>
            <td><span>@if ($c->at)<bdi dir="ltr">{{ $c->at }}</bdi>@elseif ($c->at_from || $c->at_to)بين <bdi dir="ltr">{{ $c->at_from ?? '؟' }}</bdi> و<bdi dir="ltr">{{ $c->at_to ?? '؟' }}</bdi>@elseلم يقل النظامُ متى@endif</span></td>
            <td><span><bdi dir="ltr">{{ trim(($c->device_model ?? $c->platform ?? '') . ' ' . $c->os) ?: '—' }}</bdi>@if ($c->installation_id)<br><small class="sub">تثبيت <bdi class="mono ltr">{{ substr($c->installation_id, 0, 8) }}</bdi></small>@endif</span></td>
            <td><span><bdi class="mono ltr">{{ $c->release ?? '—' }}</bdi></span></td>
            <td><span>{{ \App\Support\Ops\AppCrash::REASONS[$c->reason] ?? $c->reason }}@if ($c->foreground !== null)، {{ $c->foreground ? 'وهو مفتوحٌ أمامه' : 'وهو في الخلفيّة' }}@endif @if ($c->hang_ms !== null)<br><small class="sub">تجمّد {{ number_format($c->hang_ms / 1000, 1) }} ث</small>@endif @if ($c->rss_kb !== null)<br><small class="sub">ذاكرتُه {{ number_format($c->rss_kb / 1024) }} م.ب</small>@endif</span></td></tr>@endforeach</tbody></table></div></li>
    @endif

    {{-- (WP-3.4) عيّنات الوقوع: «أيُّ طلبٍ سبّبه بالضبط؟» — عيّناتٌ محدودة لا أرشيف --}}
    <li class="{{ ! is_null($occ) && $occ->isNotEmpty() ? 't-wn' : 't-g' }}">
        <h3>وتكرّر <small>عيّنات الوقوع — كلُّ صفٍّ {{ $onPhone ? 'بلاغٌ من جهاز' : 'طلبٌ حقيقيّ' }}</small></h3>
        @if (is_null($occ))
            <p class="tc-none">جدول عيّنات الوقوع غير متاح بعد — يبدأ الحفظ بعد ترحيله.</p>
        @elseif ($occ->isEmpty())
            <p class="tc-none">لا عيّنات محفوظة لهذا الخطأ — تُلتقط من لحظة تفعيل العيّنات فصاعداً.</p>
        @else
            <div class="tblwrap"><table class="tbl">
                <thead><tr>
                    @include('partials.cc.th', ['col' => 'occurred_at', 'label' => 'الوقت', 'default' => 'occurred_at'])
                    @unless ($onPhone)<th scope="col">معرّف الطلب</th>@endunless
                    <th scope="col">المستخدم</th>
                    <th scope="col">{{ $onPhone ? 'الشاشة' : 'المسار' }}</th>
                    @if ($onPhone)
                        <th scope="col">الجهاز</th>
                        <th scope="col">نسخة التطبيق</th>
                    @else
                        @include('partials.cc.th', ['col' => 'duration_ms', 'label' => 'المدة', 'default' => 'occurred_at'])
                    @endif
                </tr></thead>
                <tbody>
                @foreach ($occ as $o)
                    <tr>
                        <td title="{{ $o->occurred_at }}">{{ \Illuminate\Support\Carbon::parse($o->occurred_at)->format('Y-m-d H:i:s') }}</td>
                        @unless ($onPhone)
                            <td>@if ($o->request_id)
                                    <a href="{{ route('system.trace', $o->request_id) }}" title="أثر الطلب عبر الطبقات"><bdi class="mono ltr">{{ $o->request_id }}</bdi></a>
                                @else — @endif</td>
                        @endunless
                        <td>{{ $o->user_id ? ($users[$o->user_id] ?? 'مستخدم محذوف') : ($onPhone ? 'لا يُنسب إلى أحد' : 'زائر / نظام') }}</td>
                        <td><bdi class="mono ltr">{{ $o->route ?: ($o->url ?: '—') }}</bdi></td>
                        @if ($onPhone)
                            <td><bdi class="mono ltr">{{ json_decode((string) $o->safe_context, true)['device'] ?? '—' }}</bdi></td>
                            <td><bdi class="mono ltr">{{ $o->release ?: '—' }}</bdi></td>
                        @else
                            <td>{{ is_null($o->duration_ms) ? '—' : number_format($o->duration_ms) . ' م‌ث' }}</td>
                        @endif
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            {{ $occ->links('partials.pagination') }}
        @endif
        {{-- آخر المتأثرين — أسماءٌ بـwhereIn على المعروض فقط --}}
        @php $affected = collect($occ?->items() ?? [])->pluck('user_id')->filter()->unique()->values(); @endphp
        @if ($affected->isNotEmpty())
            <p class="who"><b>آخر المتأثرين</b>
                @foreach ($affected as $uid)<span class="bdg g">{{ $users[$uid] ?? 'مستخدم محذوف' }}</span>@endforeach
                @if (isset($e->users) && (int) $e->users > $affected->count())
                    <span class="sub">— والعدّ الكلي التقريبي {{ (int) $e->users }}@if ((int) $e->users >= 50) (٥٠ فأكثر)@endif</span>
                @endif
            </p>
        @endif
    </li>

    {{-- (WP-3.4) خطُّ الإصدار: بأيّ نسخةٍ ظهر، وبأيّها حُلّ، وبأيّها عاد --}}
    <li class="{{ $lifecycle && $e->regressed_at ? 't-bad' : ($lifecycle && $e->resolved_at ? 't-ok' : 't-g') }}">
        <h3>خطّ الإصدار</h3>
        <ul class="tc-ver">
            <li class="t-bad"><b>أول ظهور</b><span>{{ $e->first_seen?->format('Y-m-d H:i') ?? '—' }}</span>@if ($e->release ?? null)<small>النسخة <bdi class="mono ltr">{{ $e->release }}</bdi></small>@endif</li>
            @if ($lifecycle && $e->resolved_at)
                <li class="t-ok"><b>حُلّ</b><span>{{ \Illuminate\Support\Carbon::parse($e->resolved_at)->format('Y-m-d H:i') }}</span><small>@if ($e->resolved_by)بواسطة {{ $users[$e->resolved_by] ?? 'مستخدم محذوف' }}@endif @if ($e->resolved_release) {{ $onPhone ? 'وما بعد النسخة' : 'في النسخة' }} <bdi class="mono ltr">{{ $e->resolved_release }}</bdi>{{ $onPhone ? ' يُحسب عودة' : '' }}@endif</small></li>
            @endif
            @if ($lifecycle && $e->regressed_at)
                <li class="t-bad"><b>عاد بعد الحل</b><span>{{ \Illuminate\Support\Carbon::parse($e->regressed_at)->format('Y-m-d H:i') }}</span>@if ($e->regression_release)<small>في النسخة <bdi class="mono ltr">{{ $e->regression_release }}</bdi></small>@endif</li>
            @elseif ($lifecycle && ! $e->resolved_at)
                <li class="t-g"><b>الحل</b><span>لم يُحل بعد</span></li>
            @endif
        </ul>
    </li>

    {{-- أخطاء شقيقة: نفس الملف أو الرابط — أعراضٌ محتملة لعطلٍ جذريٍّ واحد --}}
    @if ($siblings->isNotEmpty())
        <li class="t-g">
            <h3>أخطاء من الملف/الرابط نفسه <small>قد تكون أعراضاً لعطلٍ جذريٍّ واحد</small></h3>
            <ul class="hops sib">
                @foreach ($siblings as $s)
                    <li><b>{{ number_format($s->count) }}×</b><a href="{{ route('errors.show', $s->id) }}"><bdi>{{ \Illuminate\Support\Str::limit($s->message, 80) }}</bdi></a><small>{{ \App\Support\Ops\ErrorTaxonomy::KINDS[$s->kind] ?? $s->kind }} · {{ $s->last_seen?->diffForHumans() }}</small></li>
                @endforeach
            </ul>
        </li>
    @endif
</ol>
<aside>
{{-- ما العمل --}}
<section class="act"><h3>ما العمل؟</h3>
    <div class="row">
        {{-- (WP-3.3) الحالاتُ الخمس من خريطة IssueState — «متجاهَل» له نموذجُه لأنه يشترط سبباً --}}
        @foreach (($lifecycle ? array_values(\App\Support\Platform\IssueState::MAP) : ['قيد المعالجة', 'محلول', 'جديد']) as $to)
            @continue($to === \App\Support\Platform\IssueState::label($e->status) || $to === 'متجاهَل')
            <form class="inline" method="POST" action="{{ route('errors.status', $e->id) }}">
                @csrf<input type="hidden" name="to" value="{{ $to }}">
                <button class="btn ghost sm">علّمه «{{ $to }}»</button>
            </form>
        @endforeach

        @if ($taskId)
            <a class="btn ghost sm" href="{{ route('m.show', ['tasks', $taskId]) }}">✅ مهمة الإصلاح ↗</a>
        @endif
        @if ($lifecycle && ($e->incident_id ?? null))
            {{-- (WP-3.4) ربطُ الحادثة: الخطأ الذي صار حادثةً يقود لصفحتها --}}
            <a class="btn ghost sm" href="{{ route('m.show', ['incidents', $e->incident_id]) }}">🚨 الحادثة المرتبطة ↗</a>
        @endif
    </div>

    @if ($lifecycle && \App\Support\Platform\IssueState::label($e->status) !== 'متجاهَل')
        {{-- التجاهل قرارٌ مسبَّب: بلا سببٍ يُرفض ٤٢٢ --}}
        <form method="POST" action="{{ route('errors.status', $e->id) }}" class="row">
            @csrf<input type="hidden" name="to" value="متجاهَل">
            <label for="igr">سبب التجاهل</label>
            <input class="inp" id="igr" name="reason" maxlength="300" required placeholder="سبب التجاهل (إلزامي)" value="{{ old('reason') }}">
            <button class="btn ghost sm">🙈 تجاهَله مع السبب</button>
            @error('reason')<span class="bdg bad">{{ $message }}</span>@enderror
        </form>
    @elseif ($lifecycle && $e->ignored_reason)
        <div class="sub" style="margin-top:8px">🙈 سبب التجاهل: {{ $e->ignored_reason }}</div>
    @endif

    @if ($lifecycle)
        {{-- كتمُ إشعارات هذه البصمة مؤقتاً (يُحترم في الإشعار — حزمة 3.5) --}}
        <form method="POST" action="{{ route('errors.status', $e->id) }}" class="row">
            @csrf<input type="hidden" name="to" value="{{ \App\Support\Platform\IssueState::label($e->status) }}">
            <label for="mtd">مدة الكتم</label>
            <select class="inp" id="mtd" name="mute_days">
                <option value="1">كتم يوماً</option><option value="7" selected>كتم أسبوعاً</option><option value="30">كتم شهراً</option>
            </select>
            <button class="btn ghost sm">🔕 اكتم الإشعار</button>
            @if ($e->muted_until && now()->lt($e->muted_until))<span class="bdg wn">مكتوم حتى {{ \Illuminate\Support\Carbon::parse($e->muted_until)->format('Y-m-d') }}</span>@endif
        </form>
    @endif

    @if (! $taskId && hub_can(auth()->user(), 'tasks', 'a'))
        {{-- الإسناد يمرّ بمهمة الإصلاح الواحدة: مسؤولٌ وأولويةٌ وموعدٌ يُختمان عليها وعلى الخطأ --}}
        <form method="POST" action="{{ route('errors.task', $e->id) }}" class="row">
            @csrf
            @if ($lifecycle)
                <label for="tas">المسؤول</label>
                <select class="inp" id="tas" name="assignee_id">
                    <option value="">بلا مسؤول</option>
                    {{-- (WP-3.4) المرشَّحون النشطون فقط — $users صارت أسماءَ المعروضين لا الجدولَ كلَّه --}}
                    @foreach ($assignees as $uid => $uname)<option value="{{ $uid }}">{{ $uname }}</option>@endforeach
                </select>
                <label for="tpr">الأولوية</label>
                <select class="inp" id="tpr" name="priority">
                    <option value="">أولوية تلقائية</option>
                    @foreach (['عاجلة', 'عالية', 'متوسطة', 'منخفضة'] as $p)<option>{{ $p }}</option>@endforeach
                </select>
                <label for="tdu">الموعد</label>
                <input class="inp" id="tdu" type="date" name="due_at">
            @endif
            <button class="btn">🛠️ حوّله لمهمة إصلاح</button>
        </form>
    @endif

    <p class="sub">
        المهمة ترث الرسالة والموضع والرابط ومعرّف الطلب — وأولويتها «عاجلة» إن تكرّر الخطأ ١٠ مرات فأكثر ما لم تُحدَّد أولوية.
    </p>
</section>

{{-- (WP-6.2) اربط هذا الخطأ بحادثةٍ مفتوحة — المرجعُ بصمتُه، فإعادةُ الربط تحديث --}}
@include('partials.incident_link', [
    'ilKind' => 'error',
    'ilRef' => $e->hash,
    'ilSummary' => 'خطأ (' . $kindLabel . '): ' . \Illuminate\Support\Str::limit($e->message, 200),
])

</aside>
</div>
@endsection
