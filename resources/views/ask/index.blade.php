@extends('layouts.app')
@section('title', 'اسأل Hub')
@section('content')

{{-- ═══ اسأل Hub (المرحلة ٣ · P3-W6) ═══

     **ولا يُعرَض في هذه الصفحة أبداً:** حمولةُ أداةٍ خام، ولا مظروفُ السياق،
     ولا سلسلةُ تفكير، ولا سرّ. المعروضُ جوابٌ مُصادَقٌ ومصادرُ **قرأها
     الخادمُ** — لا مراجعُ ادّعاها النموذج. --}}

<div class="aq {{ $result || ($thread ?? null) ? 'busy' : '' }}">
<main class="aq-main">
{{-- ── التوافرُ يُقال ولا يُخفى: إخفاءُ الصفحةِ عند انقطاعِ خدمةٍ يجعل
     صاحبَ الصلاحيّةِ يظنّ أنّه فقدها ── --}}
@if (! $ready)
    <div class="tk-note wn"><b>المساعدُ غيرُ متاحٍ الآن.</b> {{ $whyNot }}
            <span>وهذه <b>ليست</b> مسألةَ صلاحيّة — صلاحيّتُك قائمة.</span>
            {{--
                **ومن يملك الإصلاحَ يُعطى الطريقَ إليه.**
                رسالةٌ تقول «غيرُ متاح» ولا تقول أين يُصلَح تترك صاحبَ
                المركزِ يبحث — **وهو يملك الإصلاحَ ويقف حيث لا يعرف**.
                ومن لا يملكه لا يُعرَض له الرابطُ فلا يُرسَل إلى بابٍ مغلق.
            --}}
            @if ($canFix ?? false)
                <a class="btn p sm" href="{{ route('ai.index') }}">افتح مركزَ الذكاءِ وأكمِل التهيئة →</a>
            @endif
    </div>
@endif

{{-- ── السجلُّ الذي يُسأل عنه: عنوانُه كما هو الآن، لا كما حُفظ ── --}}
@if ($about && ! $about['available'])
    <div class="tk-note wn">السجلُّ الذي كانت عنه هذه المحادثةُ ليس متاحاً لك الآن، فلا تُكمَل.
        <a class="btn sm" href="{{ route('ask.index') }}">ابدأ سؤالاً جديداً</a></div>
@elseif ($about && ($result || $thread))
    @include('ask._about')
@endif
@if ($file)
    <div class="aq-about" data-ask-has-file><p><small>الملفُّ المرفق، {{ $file['size'] }}</small><b>{{ $file['name'] }}</b></p>
        <small>{{ $thread ? 'يُحفظ نصُّه مشفَّراً مع هذه المحادثة ويُمحى معها' : 'المحادثاتُ لا تُحفظ الآن: أرفِقه من جديدٍ مع السؤالِ التالي عنه' }}</small></div>
@endif

@if ($memory && $thread)
    <section class="aq-said" data-ask-history>
        <header><h3>{{ $about ? 'المحادثة' : $thread->title }}</h3>
            <form method="POST" action="{{ route('ask.forget') }}" data-confirm-native="تُمحى هذه المحادثة نهائيّاً — متابعة؟">@csrf
                <input type="hidden" name="thread" value="{{ $thread->id }}">
                <button class="btn ghost sm">🗑️ امحُ هذه المحادثة</button>
            </form></header>
        @foreach ($turns as $turn)
            <article>
                <p class="aq-q"><span class="vh">سألتَ: </span>{{ $turn['question'] }}</p>
                @if ($turn['answer'] !== null)
                    <div class="askanswer">{{ $turn['answer'] }}</div>
                    @include('ask._figures', ['sets' => $turn['figures']])
                @elseif ($turn['hidden'])
                    <div class="tk-hint" data-ask-hidden><span class="bdg wn">أُخفي الجواب</span> {{ $turn['hidden_note'] }}</div>
                @elseif (in_array($turn['failure'], \App\Support\Ai\Ask\QuestionGuard::CODES, true))
                    <div class="askanswer">{{ $failures[$turn['failure']] }}</div>
                @else
                    <div class="tk-hint"><span class="bdg wn">لم يُجَب</span> {{ $failures[$turn['failure']] ?? 'تعذّر الجواب' }}</div>
                @endif
            </article>
        @endforeach
    </section>
@endif

{{-- ── الجواب: خطواتُ القراءةِ ثم ما بُني عليها ── --}}
@if ($result)
    <section class="aq-ans">
    @if ($asked)<p class="aq-q">{{ $asked }}</p>@endif
    @if ($result['waiting'] ?? null)
        @include('ask._waiting', ['w' => $result['waiting']])
    @elseif ($result['ok'])
        {{-- ── المصادر: ما قرأه الخادمُ فعلاً ── --}}
        <ol class="aq-steps" aria-label="المصادر">
            @forelse ($result['sources'] as $s)
                <li class="{{ $s['complete'] && empty($s['partial']) ? '' : 'cut' }}"><i aria-hidden="true">{{ $s['n'] }}</i><span>قرأ <b>{{ $s['label'] ?? $s['module'] ?? 'قراءةٌ عامّة' }}</b>
                    <small>{{ $s['tool'] === \App\Support\Ai\Ask\Tools\ReadAttachment::KEY ? \App\Support\Platform\Counted::of($s['rows'], 'piece') : $s['rows'] . ' صفّاً' }}، {{ $s['complete'] ? (empty($s['partial']) ? 'كامل' : 'حقولُه ناقصة') : 'مقصوص' }} · <span class="mono ltr">{{ $s['tool'] }}</span></small>@if (($s['fields_left'] ?? 0) > 0)<small>لم يصل المساعدَ {{ \App\Support\Platform\Counted::of($s['fields_left'], 'field') }} مما تراه في السجل نفسه.</small>@endif</span></li>
            @empty
                <li class="none"><span><b>لا مصدرَ بياناتٍ لهذا الجواب.</b> <small>أُجيب من التعليماتِ وحدَها — ولم تُقرأ سجلّاتٌ.</small></span></li>
            @endforelse
        </ol>
        {{-- نصٌّ مهروبٌ كاملاً: ردُّ النموذجِ **بياناتٌ غيرُ موثوقة** حتّى
             في العرض — فلا `{!! !!}` هنا ولا Markdown يُصيَّر. --}}
        <div class="askanswer lead-a">{{ $result['answer'] }}</div>
        @include('ask._blocks', ['blocks' => $result['blocks'] ?? []])
        @include('ask._figures', ['sets' => \App\Support\Ai\Ask\AskFigures::shape(auth()->user(), $result['sources'])])
        @if ($result['partial'])
            <p><span class="bdg wn">جوابٌ جزئيّ</span> {{ $result['message'] }}</p>
        @endif
        <p class="tk-hint">المصادر ({{ count($result['sources']) }}) ما <b>قرأه الخادمُ فعلاً</b> بصلاحيّتِك — لا ما ذكره النموذج.</p>
    @elseif (in_array($result['failure'], \App\Support\Ai\Ask\QuestionGuard::CODES, true))
        {{-- أجاب الخادمُ نفسُه بالطريق المشروع: جوابٌ لا عطل، فلا «تعذّر» ولا رمز --}}
        <div class="askanswer lead-a">{{ $result['message'] }}</div>
    @else
        <div class="tk-note wn"><b>تعذّر الجواب</b> {{ $result['message'] }} <span class="mono ltr">{{ $result['failure'] }}</span>
                {{-- **وحيث تُقرَأ الرسالةُ يُقال السبب.** رسالةُ «بلغ الجوابُ
                     سقفَ طولِه» تُرسل قارئَها إلى رفعِ السقفِ — وقد يكون
                     السقفُ سليماً والمُتقاسِمُ هو العلّة. --}}
                @if (($advisory ?? null) && \App\Support\Ai\Ask\AskModelAdvisory::warns($advisory)
                     && in_array($result['failure'], ['OUTPUT_LIMIT', 'MODEL_REASONED_ONLY'], true))
                    <span class="mut">{{ $advisory['say'] }}</span>
                    <span><a class="btn sm" href="{{ route('ai.profiles.index') }}">راجِع سلسلةَ الغرض ←</a></span>
                @endif
        </div>
    @endif
    {{-- معلوماتُ التوجيهِ بالقدرِ المناسب — **ولا اسمَ مزوّدٍ ولا مفتاح** --}}
    <p class="tk-hint">زمنُ المعالجة {{ $result['meta']['ms'] }}م · معرّفُ الطلب <span class="mono ltr">{{ $result['meta']['correlation'] }}</span>
        @if (! $result['meta']['live'] && ! isset($result['waiting'])) · <span class="bdg wn">لا توليدَ حقيقيّاً بعد</span>@endif</p>
    </section>
@endif

{{-- ── السؤال ── ومحادثةٌ ذهب سجلُّها لا تُكمَل --}}
@if (! $about || $about['available'])
@if ($about && $ready)
    {{-- بلا نصٍّ من العميل: وحدةٌ ومعرّف، والخادمُ يصوغ السؤال. وزرُّه في بطاقة السجل --}}
    <form method="POST" action="{{ route('ask.run') }}" id="asksum" data-ask-form>@csrf
        <input type="hidden" name="module" value="{{ $about['module'] }}"><input type="hidden" name="id" value="{{ $about['id'] }}">
    </form>
@endif
<form method="POST" action="{{ route('ask.run') }}" class="aq-box" id="askform" enctype="multipart/form-data" data-noxhr data-ask-form>@csrf
    @if ($memory && $thread)<input type="hidden" name="thread" value="{{ $thread->id }}">
    @elseif ($about)<input type="hidden" name="module" value="{{ $about['module'] }}"><input type="hidden" name="id" value="{{ $about['id'] }}">@endif
    <h2><label for="ask-q">{{ $result || ($thread ?? null) ? 'تابِع السؤال' : ($about ? 'اسأل عن ' . $about['noun'] : 'اسأل Hub عن عملك') }}</label></h2>
    @if ($about && ! $result && ! $thread)@include('ask._about')@endif
    <div class="aq-in">
        <textarea name="q" id="ask-q" rows="2" maxlength="{{ $limits['question'] }}"
                  placeholder="{{ $about ? 'مثال: ما الذي ينتهي قريباً فيه؟' : 'مثال: ما المشاريعُ المتأخّرةُ لديّ؟' }}"
                  aria-describedby="askhelp"
                  @disabled(! $ready)>{{ old('q', $typed ? $asked : \Illuminate\Support\Str::limit(hub_str(request()->query('q')), $limits['question'], '')) }}</textarea>
        <button class="btn p" @disabled(! $ready) data-ask-submit>اسأل</button>
    </div>
    @if ($ready)
        <div class="aq-att">
            <label class="btn ghost sm pointer">📎 {{ $file && $thread ? 'أرفِق ملفّاً بدلَه' : 'أرفِق ملفّاً' }}<input type="file" name="file" class="vh" accept="{{ $fileTakes['types'] }}" aria-describedby="askfile-takes" data-ask-file="{{ $fileTakes['kb'] * 1024 }}"></label>
            <span data-ask-picked role="status"></span><button type="button" class="btn ghost sm" data-ask-unpick hidden>أزِله</button>
            @if ($voice)<button type="button" class="btn ghost sm" data-ask-voice="{{ route('ask.voice') }}" data-most="{{ $voice['max_seconds'] }}" aria-describedby="askvoice-note" hidden>🎙️ قل سؤالك</button><button type="button" class="btn ghost sm" data-ask-voice-drop hidden>ألغِ التسجيل</button><span data-ask-voice-said role="status"></span>@endif
            <small id="askfile-takes">PDF أو نصّ (TXT وMD وCSV وJSON)، حتى {{ $fileTakes['size'] }} و{{ $fileTakes['pages'] }} صفحة</small>
        </div>
    @endif
    @if ($voice)<p class="tk-hint" id="askvoice-note">يُرسل صوتك إلى مزوّد الذكاء ليعود نصّاً هنا، ثم يُمحى التسجيل. اقرأه قبل أن تسأل.</p>
    @elseif ($voiceWhy)<p class="tk-hint">السؤال بالصوت مفعّل ولا يعمل بعد. {{ $voiceWhy }}</p>@endif
    <p class="askwait" hidden aria-live="polite">⏳ يقرأ ويجيب…</p>
    <p class="tk-hint"><b>والجوابُ لا يتجاوز صلاحيّتَك:</b> {{ $modules }} وحدةً متاحةً لك ·
        @if ($profile)غرضُ التوجيه: <b>{{ $profile }}</b>@else لا غرضَ توجيهٍ مُهيَّأ @endif</p>
        {{-- ── **والسقفُ وحدَه لا يكفي: من يتقاسمه معه؟** (قبولُ الإنتاج · `92dbd557`) ──

             سؤالٌ أخفق بـ`OUTPUT_LIMIT` وسقفُه سبعُمئةٍ معروضةٌ فوق. وسبعُمئةٍ
             تكفي جملةً عربيّةً عشرَ مرّات — **فالسقفُ لم يكن صغيراً، بل كان
             مقسوماً**: نموذجٌ يُفكّر يُنفق منه قبل أن يكتب حرفاً يُرى.

             ويُعرَض **لمن يملك التبديلَ وحدَه** — فاسمُ النموذجِ وقدراتُه
             تفصيلُ بنيةٍ لا يخصّ السائل. --}}
        {{-- **وسمٌ لا فقرة** (`21b7633f`): كانت الجملةُ الكاملةُ تُطبَع هنا
             فتُزاحم مربّعَ السؤالِ وتُقرأ عطلاً. فصارت **وسماً** يحمل تفصيلَه
             في `title`، وموضعُ الشرحِ الكاملِ لوحةُ الإخفاقِ ومركزُ الذكاء. --}}
        @if ($advisory ?? null)
            <div>
                <small class="mut">
                    <span class="bdg {{ \App\Support\Ai\Ask\AskModelAdvisory::warns($advisory) ? 'wn' : 'ok' }}"
                          title="{{ $advisory['say'] }}">{{ \App\Support\Ai\Ask\AskModelAdvisory::TAG[$advisory['code']] }}</span>
                    @if (\App\Support\Ai\Ask\AskModelAdvisory::warns($advisory))
                        <a href="{{ route('ai.profiles.index') }}">راجِع سلسلةَ الغرض ←</a>
                    @endif
                </small>
            </div>
        @endif

    <details class="tk-more"><summary>حدودُ السؤال</summary>
        <small id="askhelp">حتّى {{ $limits['question'] }} حرفاً · يقرأ المساعدُ حتّى
            {{ $limits['steps'] }} خطواتِ قراءةٍ و{{ $limits['rows'] }} صفّاً لكلِّ خطوة
            {{-- **وسقفُ المخرَجِ يُعرَض** — رسالةُ `OUTPUT_LIMIT` تُحيل إليه --}}
            · وسقفُ الجوابِ {{ $limits['output'] }} رمزاً لكلِّ خطوة.</small></details>
</form>
@endif
{{-- ── يُجاب من «صندوقي» بلا نموذج، فلا ينتظر جاهزيّةَ المساعد ── --}}
@if (! $about && ! $result && ! $thread)
    <form method="POST" action="{{ route('ask.run') }}" class="aq-now" data-ask-form>@csrf
        <input type="hidden" name="q" value="ماذا ينتظرني؟">
        <button class="btn {{ $ready ? 'ghost' : 'p' }}" data-ask-submit>ماذا ينتظرني؟</button>
        <small>من «صندوقي» مباشرةً{{ $ready ? '' : '، ولا يحتاج المساعد' }}</small>
    </form>
@endif
</main>

{{-- ── ذاكرةُ المحادثة (المرحلة ٢ · AskMemory) — خيوطُك وحدَك، ولا يقرؤها غيرُك ولا المالك ── --}}
<aside class="aq-side">
@if ($memory)
    <section data-ask-threads>
        <h3>محادثاتُك @if ($thread || $about)<a class="btn ghost sm" href="{{ route('ask.index') }}">➕ محادثةٌ جديدة</a>@endif</h3>
        @forelse ($threads as $t)
            <a class="aq-t {{ $thread && $thread->id === $t->id ? 'on' : '' }}" href="{{ route('ask.index', ['thread' => $t->id]) }}" @if ($thread && $thread->id === $t->id) aria-current="page" @endif>@if ($ta = $threadsAbout[$t->id] ?? null){{ $ta['title'] ?? 'سجلٌّ ليس متاحاً لك الآن' }}<small>{{ \Illuminate\Support\Str::limit($t->title, 46) }}</small>@else{{ $t->title }}@endif<small>{{ $t->last_at?->diffForHumans() }}</small></a>
        @empty
            <p class="tk-hint">لا محادثاتٍ محفوظةٌ بعد — سؤالُك الأوّلُ يبدأ واحدة.</p>
        @endforelse
        <details class="tk-more"><summary>من يقرؤها ومتى تُمحى؟</summary>
            <p>تُحفظ مشفّرةً لك وحدَك وتُمحى بعد {{ $memoryDays }} يوماً بلا نشاط. والجوابُ المحفوظُ يُعرَض فقط
            <b>ما دامت صلاحيّتُك تشمل ما بُني عليه</b> — وسؤالُ المتابعةِ يُرسل أسئلتَك السابقةَ لا أجوبتَها،
            فيقرأ المساعدُ البياناتِ من جديد. والملفُّ الذي ترفقه لا يُحفظ، ويُحفظ نصُّه مع محادثته بالشروط نفسِها.</p>
        @if ($threads->isNotEmpty())
            <form method="POST" action="{{ route('ask.forget') }}" data-confirm-native="تُمحى كلُّ محادثاتك نهائيّاً — متابعة؟">@csrf
                <button class="btn ghost sm">🗑️ امحُ كلَّ محادثاتي</button>
            </form>
        @endif
        </details>
    </section>
@endif
    <a class="btn ghost sm" href="{{ route('morning') }}">☀️ تشغيل اليوم</a>
</aside>
</div>

<script @cspNonce>
/* حالةُ الانتظار: الضغطةُ الواحدةُ تكفي — وزرٌّ يُضغَط مرّتين يُنفق خطوتين.
   **وتقدّمُ القراءة** (المرحلة ٢): يُرسَل السؤالُ إلى ask/stream فتصل أسطرُ «يفكّر… · قرأ «المشاريع» — ١٢ صفّاً»
   أثناءَ العمل، والجوابُ **بعد مصادقة مراجعه** صفحةً كاملة. وأيُّ تعذّرٍ (متصفّحٌ قديم · انقطاع) يعود
   إلى الإرسالِ العاديّ — فالميزةُ تحسينٌ لا شرط. */
(function () {
    var forms = document.querySelectorAll('form[data-ask-form]');
    if (!forms.length) return;
    var streamUrl = @json(route('ask.stream'));
    // `inflight` محلّيٌّ عمداً: حارسُ الإرسال المزدوج العامّ يفكّ الزرَّ بعد ٢٠ ثانية، والبثُّ لا يغادر الصفحة
    var plain = false, inflight = false, dead = false;
    // «لخّص هذا» والسؤالُ المكتوبُ نموذجان يتقاسمان حالةً واحدة: سؤالٌ واحدٌ في الوقت الواحد
    var w = document.querySelector('.askwait'), all = document.querySelectorAll('[data-ask-submit]:not(:disabled)');
    var busy = function (on) { all.forEach(function (x) { x.disabled = on; }); };
    // الملفُّ المختار يُعرض اسمُه، وما جاوز الحدَّ يُقال هنا ولا يُرفع
    var pick = document.querySelector('[data-ask-file]'), picked = document.querySelector('[data-ask-picked]'), unpick = document.querySelector('[data-ask-unpick]');
    var tooBig = function () { return !!(pick && pick.files[0] && pick.files[0].size > +pick.dataset.askFile); };
    if (pick) {
        var show = function () {
            var f = pick.files[0];
            picked.textContent = f ? f.name + (tooBig() ? ' أكبرُ من الحدّ، فلا يُرسَل معه السؤال' : '') : '';
            picked.classList.toggle('over', tooBig());
            unpick.hidden = !f;
        };
        pick.addEventListener('change', show);
        unpick.addEventListener('click', function () { pick.value = ''; show(); pick.focus(); });
        show();
    }
    forms.forEach(function (form) { form.addEventListener('submit', function (e) {
        // بثٌّ انقطع بعد أن بدأ: لا يُعاد السؤالُ صامتاً (قد يكون دُفع ثمنُه) — والزرُّ الحيُّ يُعيد تحميل الصفحة
        if (inflight) { e.preventDefault(); if (dead) location.reload(); return; }
        if (form.contains(pick) && tooBig()) { e.preventDefault(); pick.focus(); return; }
        busy(true);
        if (w) { w.hidden = false; }
        if (plain || !window.fetch || !window.TextDecoder || !window.ReadableStream) return;
        e.preventDefault();
        inflight = true;
        var started = false;
        // لا يُعاد الإرسالُ إلّا إن لم يبدأ البثُّ أصلاً — فسؤالٌ بدأ العملُ عليه لا يُنفَق مرّتين
        var fallback = function () {
            if (!started) { plain = true; form.submit(); return; }
            dead = true;
            if (w) { w.textContent = '⚠️ انقطع الاتّصالُ قبل الجواب — افتح «محادثاتُك» أو أعِد تحميلَ الصفحة (الزرُّ يعيد التحميل)'; }
        };
        fetch(streamUrl, { method: 'POST', body: new FormData(form), credentials: 'same-origin',
                           headers: { 'Accept': 'text/event-stream' } })
            .then(function (res) {
                // تحويلٌ (جلسةٌ منتهية · ساعاتُ العمل · تغييرُ كلمة المرور) ⇒ إلى حيث أراد الخادم، لا «انقطاع»
                if (res.redirected) { location.assign(res.url); return; }
                if (!res.ok || !res.body || !/text\/event-stream/.test(res.headers.get('Content-Type') || '')) { fallback(); return; }
                var reader = res.body.getReader(), dec = new TextDecoder(), buf = '', done = false;
                var pump = function () {
                    return reader.read().then(function (chunk) {
                        if (chunk.done) { if (!done) fallback(); return; }
                        started = true;
                        buf += dec.decode(chunk.value, { stream: true });
                        var parts = buf.split('\n\n'); buf = parts.pop();
                        parts.forEach(function (block) {
                            var ev = (block.match(/^event: (.*)$/m) || [])[1], data = (block.match(/^data: (.*)$/m) || [])[1];
                            if (!ev || !data) return;
                            try { data = JSON.parse(data); } catch (x) { return; }
                            if (ev === 'progress') { if (w) w.textContent = '⏳ ' + data.text; busy(true); }
                            if (ev === 'error') { done = true; inflight = false; busy(false); if (w) w.textContent = '⚠️ ' + (data.text || ''); }
                            if (ev === 'done' && data.html) {
                                done = true;
                                /* الصفحةُ تُكتب فوق هذه فتبقى سياسةُ CSP الأولى — فسكربتاتُها بـnonce هذه الصفحة */
                                var own = document.querySelector('script[nonce]'), cur = own ? (own.nonce || own.getAttribute('nonce')) : '';
                                var html = (data.nonce && cur && data.nonce !== cur) ? data.html.split('nonce="' + data.nonce + '"').join('nonce="' + cur + '"') : data.html;
                                document.open(); document.write(html); document.close();
                            }
                        });
                        return pump();
                    });
                };
                return pump();
            })
            .catch(fallback);
    }); });
})();
</script>
@if ($voice)@include('ask._voice')@endif

@endsection
