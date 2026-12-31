@extends('layouts.app')
@use('App\Support\Platform\Modules\FieldMask')
@section('title', 'مركز الكود المصدري')
@section('content')
@php
    // اصطلاحُ المستودع: كلُّ قارئٍ جديد يمرّ بـhub_field_mode — الدورُ الذي
    // أُخفي عنه حقلٌ في وحدة code (من مصفوفة الأدوار) لا يراه هنا أيضاً،
    // في البطاقات والإحصاءات والنموذج سواء. صفحةُ الوحدة تحترمه أصلاً،
    // والمركزُ واجهةٌ ثانية للبيانات نفسها لا باباً خلفياً عليها.
    $cHide = collect(hub_mod('code')['fields'] ?? [])->pluck('key')
        ->filter(fn ($k) => hub_field_mode(auth()->user(), 'code', (string) $k) === 'hide')
        ->flip()->all();
@endphp
<div class="hero">
    <div>
        <h2>🌿 مركز الكود المصدري</h2>
        <div class="sub">
            خطُّ الإصدارات: كلُّ نسخةٍ عقدةٌ بسجلّ تغييراتها وحزمتها
        </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        @if ($repo && ! isset($cHide['repo']))
            <a class="btn ghost sm" href="{{ hub_safe_url($repo) }}" target="_blank" rel="noopener">🌿 المستودع ↗</a>
        @endif
        <a class="btn ghost sm" href="{{ route('m.index', 'code') }}">📋 الجدول الكامل</a>
        @if (hub_can(auth()->user(), 'code', 'a'))
            <a class="btn p sm" href="#newrel">＋ إصدار جديد</a>
        @endif
    </div>
</div>

@if ($cadence['n'])
<section class="tc-beatline {{ isset($cHide['date']) ? '' : ($cadence['tone'] === 'bad' ? 't-bad' : ($cadence['tone'] === 'wn' ? 't-wn' : 't-ok')) }}">
    @if (isset($cHide['date']))<p>تاريخ الإصدارات {{ FieldMask::TEXT }}</p>@else
    <p><b>{{ $cadence['age'] === null ? '—' : number_format($cadence['age']) }}</b> يوماً منذ آخر إصدار</p>@endif
    <dl>
        <div><dt>إصدار مسجَّل</dt><dd>{{ number_format($cadence['n']) }}</dd></div>
        @unless (isset($cHide['date']))<div><dt>متوسط الأيام بين إصدارين</dt><dd>{{ $cadence['avg'] === null ? '—' : number_format($cadence['avg']) }}</dd></div>@endunless
        @unless (isset($cHide['branch']))<div><dt>فرعاً مستعملاً</dt><dd>{{ $branchesN ?: '—' }}</dd></div>@endunless
        @if ($cadence['last'])<div><dt>آخر إصدار</dt><dd class="mono">{{ $cadence['last'] }}</dd></div>@endif
    </dl>
    @if (($cadence['age'] ?? 0) > 180)<small>مضى على آخر إصدارٍ أكثرُ من ستة أشهر — مشروعٌ بلا إصدارٍ يبدو متوقفاً لمن يقرأ سجلّه.</small>@endif
</section>
@endif

{{-- مرشّحات: تطبيقٌ أو مشروع — كما تُبدَّل المستودعات في GitHub --}}
<div class="tc-scope">
    <form method="GET" class="fg">
        @unless (isset($cHide['appId']))
        <div class="fld">
            <label for="c-app">التطبيق</label>
            <select class="inp" id="c-app" name="app">
                <option value="">كل التطبيقات</option>
                @foreach ($apps as $id => $name)
                    <option value="{{ $id }}" @selected($appId === (string) $id)>{{ $name }}</option>
                @endforeach
            </select>
        </div>
        @endunless
        @unless (isset($cHide['projectId']))
        <div class="fld">
            <label for="c-proj">المشروع</label>
            <select class="inp" id="c-proj" name="project">
                <option value="">كل المشاريع</option>
                @foreach ($projects as $id => $name)
                    <option value="{{ $id }}" @selected($projId === (string) $id)>{{ $name }}</option>
                @endforeach
            </select>
        </div>
        @endunless
        <div class="fld">
            <label>&nbsp;</label>
            <div style="display:flex;gap:8px">
                <button class="btn p">تصفية</button>
                <a class="btn ghost" href="{{ route('code.center') }}">مسح</a>
            </div>
        </div>
    </form>
    @php
        $cBranches = isset($cHide['branch']) ? [] : $branches;
        $cTags = isset($cHide['tags']) ? [] : $tags;
    @endphp
    @if ($cBranches || $cTags)
        <div class="crow" style="margin-top:8px">
            @foreach ($cBranches as $b)<span class="chip mono">🌿 {{ $b }}</span>@endforeach
            @foreach ($cTags as $t => $n)<span class="chip">{{ $t }} <b>{{ $n }}</b></span>@endforeach
        </div>
    @endif
</div>

<div class="tc-git">
    <div class="line">
        @forelse ($releases as $rel)
            <article class="{{ $rel['latest'] ? 'top' : '' }}" id="rel-{{ $rel['id'] }}">
                    <header>
                        <h3 class="mono ltr">{{ $rel['ver'] }}</h3>
                        @if ($rel['latest'])<span class="bdg ok">الأحدث</span>@endif
                        @if ($rel['bump'])<span class="bdg g" title="حجم القفزة عن سابقتها">{{ $rel['bump'] }}</span>@endif
                        @if ($rel['row']->status && ! isset($cHide['status']))<span class="bdg {{ hub_tone($rel['row']->status) }}">{{ $rel['row']->status }}</span>@endif
                        <span class="go"><a class="btn ghost xs" href="{{ route('m.show', ['code', $rel['id']]) }}">عرض</a>
                        @if (hub_can(auth()->user(), 'code', 'e'))
                            <a class="btn ghost xs" href="{{ route('m.edit', ['code', $rel['id']]) }}">تعديل</a>
                        @endif</span>
                    </header>
                    <p class="by">
                        @if ($rel['date'] && ! isset($cHide['date']))<span class="mono" title="{{ $rel['ago'] }}">{{ $rel['date'] }}</span>@endif
                        <span>{{ $rel['by'] }}</span>
                        @if ($rel['app'] && ! isset($cHide['appId']))<span>📱 {{ $rel['app'] }}</span>@endif
                        @if ($rel['row']->type && ! isset($cHide['type']))<span>{{ $rel['row']->type }}</span>@endif
                    </p>
                    @php
                        $rBranch = isset($cHide['branch']) ? null : $rel['row']->branch;
                        $rCommit = isset($cHide['commit']) ? null : $rel['row']->commit;
                    @endphp
                    @if ($rBranch || $rCommit)
                        <div class="ref mono ltr">
                            @if ($rBranch)🌿 {{ $rBranch }}@endif
                            @if ($rCommit) · ⎇ {{ \Illuminate\Support\Str::limit($rCommit, 12, '') }}@endif
                        </div>
                    @endif

                    @if ($rel['tags'] && ! isset($cHide['tags']))
                        <div class="crow" style="margin-top:6px">
                            @foreach ($rel['tags'] as $t)<span class="chip">{{ $t }}</span>@endforeach
                        </div>
                    @endif

                    @unless (isset($cHide['notes']))
                        @if (trim($rel['notes']) !== '')
                            <div class="relnotes">{!! \App\Support\Apps\CodeHub::notesHtml($rel['notes']) !!}</div>
                        @else
                            <div class="sub" style="margin-top:8px">لا سجلَّ تغييراتٍ لهذا الإصدار — وما لم يُكتب لا يُتذكَّر.</div>
                        @endif
                    @endunless

                    @if ($rel['assets'] && ! isset($cHide['file']))
                        <div class="relassets">
                            <div class="sub" style="margin-bottom:5px">📦 أصول التنزيل</div>
                            @foreach ($rel['assets'] as $as)
                                <a class="asset" href="{{ $as['url'] }}">
                                    <span class="an">{{ \Illuminate\Support\Str::limit($as['name'], 46) }}</span>
                                    <span class="sub mono">
                                        {{ $as['size'] !== null ? hub_bytes($as['size']) : '' }}
                                        @if ($as['n']) · ⬇ {{ $as['n'] }}@endif
                                    </span>
                                </a>
                            @endforeach
                        </div>
                    @endif
            </article>
        @empty
            @include('partials.empty', [
                'icon' => '🌿',
                'text' => 'لا إصدارات بعد — سجّل أول إصدارٍ برقمه وسجلّ تغييراته وحزمته.',
            ])
        @endforelse
    </div>

    {{-- إصدارٌ جديد: يُكتب من الصفحة نفسها كـ«Draft a new release» --}}
    @if (hub_can(auth()->user(), 'code', 'a'))
        <aside>
            <div class="draft" id="newrel">
                <h3 class="cardtitle">🏷️ إصدار جديد</h3>
                <form method="POST" action="{{ route('m.store', 'code') }}" enctype="multipart/form-data">
                    @csrf
                    <div class="fld">
                        <label for="n-ver">رقم النسخة <b class="req">*</b></label>
                        <input class="inp mono ltr" id="n-ver" name="ver" required placeholder="v1.4.0"
                               value="{{ old('ver') }}">
                    </div>
                    <div class="fld">
                        <label for="n-proj">المشروع <b class="req">*</b></label>
                        <select class="inp" id="n-proj" name="projectId" required>
                            <option value=""></option>
                            @foreach ($projects as $id => $name)
                                <option value="{{ $id }}" @selected($projId === (string) $id)>{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="fld">
                        <label for="n-app">التطبيق</label>
                        <select class="inp" id="n-app" name="appId">
                            <option value=""></option>
                            @foreach ($apps as $id => $name)
                                <option value="{{ $id }}" @selected($appId === (string) $id)>{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- الحقولُ المخفيّة عن الدور لا تُعرض في النموذج أيضاً —
                         ومسارُ الكتابة (fill) يتجاهلها أصلاً فلا وعدَ كاذباً --}}
                    @unless (isset($cHide['type']))
                        <div class="fld">
                            <label for="n-type">نوع الإصدار</label>
                            <select class="inp" id="n-type" name="type">
                                @foreach (collect(hub_mod('code')['fields'])->firstWhere('key', 'type')['options'] as $o)
                                    <option value="{{ $o }}">{{ $o }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endunless
                    @unless (isset($cHide['status']))
                        <div class="fld">
                            <label for="n-status">الحالة</label>
                            <select class="inp" id="n-status" name="status">
                                @foreach (collect(hub_mod('code')['fields'])->firstWhere('key', 'status')['options'] as $o)
                                    <option value="{{ $o }}" @selected($o === 'مسودة')>{{ $o }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endunless
                    @unless (isset($cHide['date']))
                        <div class="fld">
                            <label for="n-date">تاريخ الإصدار</label>
                            <input class="inp" id="n-date" type="date" name="date" value="{{ now()->toDateString() }}">
                        </div>
                    @endunless
                    @unless (isset($cHide['branch']))
                        <div class="fld">
                            <label for="n-branch">الفرع</label>
                            <input class="inp mono ltr" id="n-branch" name="branch" placeholder="main">
                        </div>
                    @endunless
                    @unless (isset($cHide['notes']))
                        <div class="fld">
                            <label for="n-notes">سجل التغييرات</label>
                            <textarea class="inp" id="n-notes" name="notes" rows="6"
                                      placeholder="- أضيف كذا&#10;- أُصلح كذا&#10;**ملاحظة:** …"></textarea>
                            <span class="sub fhint">يُنسَّق بـMarkdown خفيف: قوائم، عناوين، **غامق**، `شيفرة`.</span>
                        </div>
                    @endunless
                    @unless (isset($cHide['file']))
                        <div class="fld">
                            <label for="n-file">حزمة الإصدار</label>
                            <input class="inp" id="n-file" type="file" name="file">
                            <span class="sub fhint">حتى {{ hub_upload_cap()['label'] }} — بعدّاد تقدّمٍ أثناء الرفع</span>
                        </div>
                    @endunless
                    <button class="btn p" style="margin-top:10px">🏷️ إصدار</button>
                </form>
            </div>

        </aside>
    @endif
</div>

@endsection
