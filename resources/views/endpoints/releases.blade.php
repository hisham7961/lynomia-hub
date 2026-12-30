@extends('layouts.app')
@section('title', 'مركز تنزيل الوكيل')
@section('content')
{{-- (Work OS · الطور L · WP-L.2 · §44/§62) إصداراتُ وكيل النقاط الطرفية —
     ثنائيّاتٌ خام تحت storage/app (لا public)، تجزئتُها sha256 محسوبةٌ خادمياً،
     وحالةُ توقيعها **صادقة (C15)**: لا شهادةَ Authenticode ولا Developer ID
     مُهيّأة → «UNSIGNED DEVELOPMENT BUILD» بلا ادّعاء. الإدارةُ للمالك وحدَه. --}}
<div class="hero">
    <div>
        <h2>📦 مركز تنزيل الوكيل</h2>
        <div class="sub">
            كلُّ تنزيلٍ مُصادَقٌ ومُسجَّل، والجهازُ يتحقّق من التجزئة قبل أي تبديل
        </div>
    </div>
</div>

{{-- شريطُ الصدق — يبقى ما بقيت إصداراتٌ غيرُ موقَّعة (لا توقيعَ زائفاً أبداً) --}}
<div class="flash wn">
    ⚠️ <b>{{ \App\Models\EndpointRelease::UNSIGNED_LABEL }}</b> —
    {{ \App\Models\EndpointRelease::UNSIGNED_NOTICE }}.
</div>

@if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if (session('err'))<div class="flash bad">{{ session('err') }}</div>@endif
@if ($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif

<section class="tc-crates">
    <h3>الإصدارات</h3>
    @if ($releases->isEmpty())
        <p class="tc-none">لا إصدارَ منشوراً بعد — يُبنى الوكيلُ في CI (‏go build عبر المنصّات) ويُنشر هنا مع تجزئته.</p>
    @else
        @php
            $stateBadge = ['published' => ['منشور', 'ok'], 'draft' => ['مسوَّدة', 'wn']];
            $rolloutLabel = ['all' => 'الأسطول كاملاً', 'company' => 'شركةٌ بعينها', 'percentage' => 'canary مرحليّ'];
        @endphp
        @foreach ($releases as $rel)
            @php [$stLbl, $stTone] = $stateBadge[$rel->state] ?? [$rel->state, 'wn']; $rw = $rel->rollout_scope === 'percentage' ? (int) $rel->rollout_percentage : 100; @endphp
            <article class="{{ $rel->state === 'draft' ? 'draft' : '' }}">
                <div class="v"><b class="ltr">{{ $rel->version }}</b><span class="mono ltr">{{ $rel->os }}/{{ $rel->arch }}</span><span class="bdg {{ $stTone }}">{{ $stLbl }}</span></div>
                <div class="d">
                    <p class="roll"><span>{{ $rolloutLabel[$rel->rollout_scope] ?? $rel->rollout_scope }}@if ($rel->rollout_scope === 'percentage') <span dir="ltr">{{ $rw }}%</span>@endif</span><i aria-hidden="true" style="--w:{{ $rel->state === 'draft' ? 0 : $rw }}%"></i></p>
                    {{-- التجزئةُ كاملةً قابلةً للنسخ — المثبِّتُ اليدويّ يقارنها قبل التشغيل --}}
                    <p class="mono ltr hash">sha256 {{ $rel->sha256 }}</p>
                    <p>
                        @if ($rel->signing_status === 'signed')
                            <span class="bdg ok">موقَّع</span>
                        @else
                            {{-- الصدقُ حرفياً (C15): لا «موقَّع» زائفاً ولا توقيعَ ذاتيّاً مسرحيّاً --}}
                            <span class="bdg wn" dir="ltr">{{ \App\Models\EndpointRelease::UNSIGNED_LABEL }}</span>
                        @endif
                        {{-- محورُ التوثيق المنفصل (ماك) — 'not-configured' صادقٌ بلا notarytool --}}
                        @if ($rel->notarization_status === 'notarized')
                            <span class="bdg ok" dir="ltr">notarized</span>
                        @elseif ($rel->os === 'macos')
                            <span class="bdg wn" dir="ltr">notarization: not-configured</span>
                        @endif
                        {{ number_format((int) $rel->size / 1024, 0) }} ك.ب · {{ $downloads[$rel->id] ?? 0 }} تنزيلات · نُشر {{ $rel->created_at?->format('Y-m-d H:i') }}
                        @if ($rel->build_number) · <span dir="ltr">build {{ $rel->build_number }}</span>@endif
                        @if ($rel->min_agent_version) · <span dir="ltr">≥ وكيل {{ $rel->min_agent_version }}</span>@endif
                    </p>
                    @if ($rel->notes)<p>{{ $rel->notes }}</p>@endif
                </div>
                <div class="a">
                    <a class="btn sm" href="{{ route('endpoints.releases.download', $rel->id) }}">⬇️ تنزيل</a>
                    @if ($rel->state === 'draft')
                        <form method="post" action="{{ route('endpoints.releases.publish', $rel->id) }}"
                              data-confirm-native="نشرُ المسوَّدة {{ $rel->version }}؟ سيبتلعها الأسطولُ ضمن رقعة طرحها.">
                            @csrf
                            <button class="btn sm">نشر</button>
                        </form>
                    @endif
                    <form method="post" action="{{ route('endpoints.releases.delete', $rel->id) }}"
                          data-confirm-native="سحبُ الإصدار {{ $rel->version }}؟ بيانُ التحديث لن يقدّمه بعد الآن.">
                        @csrf
                        <button class="btn sm danger">سحب</button>
                    </form>
                </div>
            </article>
        @endforeach
    @endif
</section>

<section class="tc-form">
    <h3>نشرُ إصدارٍ جديد <small>ثنائيّةٌ خام من بناء CI (‏.exe لويندوز، داروين لماك) — التجزئةُ والحجمُ يُحسبان خادمياً، والحالةُ unsigned-dev بالبناء</small></h3>
    <form method="post" action="{{ route('endpoints.releases.store') }}" enctype="multipart/form-data">
        @csrf
        <div class="wide"><label for="rl-f">ملف الإصدار</label><input id="rl-f" type="file" name="file" class="inp" required></div>
        <div><label for="rl-v">النسخة</label><input class="inp" id="rl-v" name="version" placeholder="1.4.0" dir="ltr" required></div>
        <div><label for="rl-o">نظام التشغيل</label><select id="rl-o" name="os" class="inp" required>
            @foreach (\App\Models\EndpointRelease::OSES as $os)<option value="{{ $os }}">{{ $os }}</option>@endforeach
        </select></div>
        <div><label for="rl-a">المعماريّة</label><select id="rl-a" name="arch" class="inp" required>
            @foreach (\App\Models\EndpointRelease::ARCHES as $a)<option value="{{ $a }}">{{ $a }}</option>@endforeach
        </select></div>
        <div><label for="rl-b">رقم البناء (اختياري)</label><input class="inp" id="rl-b" name="build_number" dir="ltr"></div>
        <div><label for="rl-m">أدنى نسخةِ وكيل (اختياري)</label><input class="inp" id="rl-m" name="min_agent_version" dir="ltr"></div>
        {{-- دورةُ الحياة (§6): منشورٌ فوراً (توافقُ السلوك) أو مسوَّدةٌ لا يقدّمها البيان --}}
        <div><label for="rl-s">الحالة</label><select id="rl-s" name="state" class="inp">
            <option value="published">نشرٌ فوريّ</option>
            <option value="draft">مسوَّدة</option>
        </select></div>
        {{-- رقعةُ الطرح المرحليّ (§7): الأسطولُ كاملاً افتراضاً (غيرُ مُلزَمٍ) --}}
        <div><label for="rl-r">نطاق الطرح</label><select id="rl-r" name="rollout_scope" class="inp">
            <option value="all">الأسطول كاملاً</option>
            <option value="percentage">canary بنسبة</option>
            <option value="company">شركةٌ بعينها</option>
        </select></div>
        <div><label for="rl-p">نسبة canary</label><input class="inp" id="rl-p" name="rollout_percentage" type="number" min="0" max="100" value="100"></div>
        <div><label for="rl-c">شركةُ الطرح</label><select id="rl-c" name="rollout_company_id" class="inp">
            <option value="">— شركةُ الطرح —</option>
            @foreach ($companies as $co)<option value="{{ $co->id }}">{{ $co->name_ar }}</option>@endforeach
        </select></div>
        <div class="wide"><label for="rl-n">ملاحظات (اختياري)</label><input class="inp" id="rl-n" name="notes"></div>
        <button class="btn p">نشر الإصدار</button>
        <p class="sub">يتطلب تصعيدَ هوية (step-up). التوقيعُ والتوثيقُ صادقان بالبناء — لا يُدخَلان.</p>
    </form>
</section>
@endsection
