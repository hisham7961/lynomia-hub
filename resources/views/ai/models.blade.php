@extends('layouts.app')
@section('title', 'نماذج ' . $provider->label)
@section('content')

{{-- ═══ سجلُّ نماذجِ مزوّد — الخطواتُ الأربع (المرحلة ٢ · W5) ═══
     اكتشاف ← مراجعة ← اختيار ← تهيئة. والمراجعةُ تُظهر **ما نجهله** كما تُظهر
     ما نعرفه: «غيرُ معروف» ليست «غيرُ مدعوم»، والاختيارُ الأعمى توجيهٌ أعمى. --}}

@php
    $badge = function ($fact) {
        $v = $fact['v'] ?? ($fact['supported'] ?? null);
        if ($v === true)  return ['ok', 'مدعومة'];
        if ($v === false) return ['', 'غيرُ مدعومة'];
        return ['wn', 'غيرُ معروفة'];
    };
@endphp

<div class="tk-top"><h2>نماذج {{ $provider->label }}</h2><p>اكتشافٌ ثم مراجعةٌ ثم اختيارٌ ثم تهيئة، <b>والاكتشافُ لا يُفعِّل شيئاً</b></p>
    <a class="btn ghost sm" href="{{ route('ai.models.all') }}">🧠 كلُّ النماذج</a>
    {{-- **شرطُ العرضِ = شرطُ الباب** (W8) --}}
    @if ($manage ?? true)
    {{-- **بابُ الإضافةِ الحقيقيُّ أوّلاً.** كان مدفوناً في قسمٍ مطويّ بينما
         الزرُّ البارزُ يقرأ سجلَّ البوّابةِ وحدَه — وكلُّ ما فيه مستورَدٌ
         سلفاً فيُعرَض **مُعطَّلاً**. فبدا النظامُ يرفض إضافةَ نموذجٍ ثانٍ،
         وهو إنّما يُخفي الباب. --}}
    <a class="btn p sm" href="{{ route('ai.models.browse', $provider) }}">🔍 اكتشافُ النماذجِ وإضافتُها</a>
    <a class="btn ghost sm" href="{{ route('ai.models.reconcile', $provider) }}">🔁 المطابقةُ مع البوّابة</a>
    <form method="POST" action="{{ route('ai.models.discover', $provider) }}">@csrf
        <button class="btn ghost sm">🔎 سجلُّ البوّابة</button>
    </form>
    <form method="POST" action="{{ route('ai.models.refresh', $provider) }}">@csrf
        <button class="btn ghost sm">🔄 تحديثُ المعرفة</button>
    </form>
    @endif
</div>

@include('ai._sections')

@if ($discovery !== 'live')
    <div class="tk-note">
            <b>{{ $discovery === 'manual' ? 'لا اكتشافَ آليَّ لهذا المزوّد' : 'الاكتشافُ من قائمةٍ ساكنة' }}</b>
            <span>{{ $note ?? 'تُضاف النماذجُ يدويّاً بأسمائِها عند المزوّد.' }}</span>
    </div>
@endif

{{-- ═══ ② المراجعة — ما نعرفه وما نجهله قبل الاختيار ═══ --}}
@if (($manage ?? true) && $candidates !== [])
<div class="ai-form">
    <h3>مرشَّحون للاستيراد <span class="mut">({{ count($candidates) }})</span></h3>
    @if ($unowned > 0)
        <div class="sub mut">وعند البوّابةِ {{ $unowned }} نموذجاً باعتمادٍ آخر — لا تخصّ هذا المزوّد.</div>
    @endif

    <form method="POST" action="{{ route('ai.models.import', $provider) }}">@csrf
        @foreach ($candidates as $c)
            <div class="md-cand">
                <label>
                    <input type="checkbox" name="models[]" value="{{ $c['litellm_model_name'] }}"
                           @disabled($c['already_imported'])>
                    <b class="mono ltr">{{ $c['litellm_model_name'] }}</b>
                    <span class="mut mono ltr">{{ $c['upstream_model'] }}</span>
                    @if ($c['already_imported'])<span class="bdg">مستورَدٌ سلفاً</span>@endif
                </label>
                <div class="sub">
                    @foreach ($c['capabilities'] as $k => $f)
                        @php([$cls, $lbl] = $badge($f))
                        @if (($f['v'] ?? null) !== false)
                            <span class="bdg {{ $cls }}" title="{{ $lbl }} · المصدر: {{ $f['src'] }}">{{ $k }}</span>
                        @endif
                    @endforeach
                </div>
            </div>
        @endforeach
        <div>
            <button class="btn">⬇️ استورد المُختار — <b>مُعطَّلاً</b></button>
            <span class="mut">يُطلَب تأكيدُ هويّتِك.</span>
        </div>
    </form>
</div>
@endif

{{-- ═══ التسجيلُ اليدويّ ═══ --}}
@if ($manage ?? true)
<div>
    <details class="tk-more">
        <summary><b>➕ تسجيلُ نموذجٍ يدويّاً</b>
            <span class="mut">متقدّم — والمسارُ الطبيعيُّ هو 🔍 اكتشافُ النماذج</span></summary>
        <div class="sub mut">
            <b>لا تحتاج هذا في الأغلب.</b> اضغط
            <a href="{{ route('ai.models.browse', $provider) }}">🔍 اكتشافَ النماذج</a>
            واختر من قائمةٍ حقيقيّة. وهذا البابُ لمزوّدٍ لا تعرف البوّابةُ نماذجَه،
            أو لنموذجٍ لم يبلغ الكتالوجَ بعد.
        </div>
        <form method="POST" action="{{ route('ai.models.register', $provider) }}" class="grid">@csrf
            <label>
                <span>الاسم في Hub<b class="req">*</b></span>
                <input type="text" name="hub_name" class="ltr" maxlength="191" value="{{ old('hub_name') }}"
                       placeholder="hub-general">
                <small class="mut">حروفٌ وأرقامٌ و<span class="mono ltr">. _ -</span> — وهو ما تناديه به داخل Hub.</small>
            </label>
            <label>
                <span>اسم النموذج عند المزوّد<b class="req">*</b></span>
                <input type="text" name="upstream" class="ltr" maxlength="300" value="{{ old('upstream') }}">
                <small class="mut">كما يكتبه المزوّدُ حرفاً — Hub لا يُخمّنه.</small>
            </label>
            <div><button class="btn">➕ سجّل واستورد <b>مُعطَّلاً</b></button></div>
        </form>
    </details>
</div>
@endif

{{-- ═══ ③④ السجلُّ — الاختيارُ والتهيئة ═══ --}}
<div class="md-shelf">
    <h3>النماذجُ المُسجَّلة <span class="mut">({{ $models->count() }})</span></h3>

    @forelse ($models as $m)
        <article class="md-book {{ $m->enabled ? 'on' : '' }}">
            <span class="md-spine {{ 'h-' . \App\Support\Platform\Modules\Face::hue($m->family ?: $m->litellm_model_name) }}" aria-hidden="true">{{ mb_strtoupper(mb_substr($m->display_name, 0, 2)) }}</span>
            <div class="md-face">
                <b>{{ $m->display_name }}</b>
                <span class="mut mono ltr">{{ $m->litellm_model_name }}</span>
                <div class="sub">
                    <span class="bdg {{ $m->enabled ? 'ok' : '' }}">{{ $m->enabled ? 'مُفعَّل' : 'مُعطَّل' }}</span>
                    <span class="bdg">أولويّة {{ $m->priority }}</span>
                    @if ($m->max_classification)<span class="bdg">{{ \App\Support\Ai\Privacy\OutboundPolicy::said($m->max_classification) }}</span>@endif
                    @foreach ((array) $m->tags as $t)<span class="bdg">{{ $t }}</span>@endforeach
                </div>

                {{-- القدراتُ بمصدرِها — و«غيرُ معروفة» تُقال ولا تُخفى --}}
                <div class="sub">
                    @foreach ((array) $m->capabilities as $k => $f)
                        @php([$cls, $lbl] = $badge($f))
                        <span class="bdg {{ $cls }}" title="{{ $lbl }} · المصدر: {{ $f['src'] ?? 'unknown' }}">{{ $k }}</span>
                    @endforeach
                </div>

                <div class="sub mut">
                    @php($lim = (array) $m->limits)
                    نافذة: {{ $lim['context_window']['v'] ?? '—' }} ·
                    أقصى مخرَج: {{ $lim['max_output_tokens']['v'] ?? '—' }} ·
                    @php($pr = (array) $m->pricing)
                    سعرٌ <b>تقديريّ</b>: {{ $pr['input_per_1k']['v'] ?? '—' }}/{{ $pr['output_per_1k']['v'] ?? '—' }}
                    {{ $pr['currency'] ?? '' }} لكلِّ ألفِ رمز
                    <span title="الحسابُ من خريطةِ الحزمةِ لا من فاتورةِ المزوّد">ⓘ</span>
                </div>
            </div>

            {{-- ═══ الحالُ والمصدرُ والتحقّق — تُقال ولا تُخمَّن ═══ --}}
            <div class="sub md-src">
                <span class="mono ltr" title="معرّفُ النموذجِ عند المزوّد">{{ $m->upstream_model }}</span>
                @if ($m->discovery_source)
                    <span class="bdg" title="من أين عرفناه">{{ $m->discovery_source }}</span>
                @endif
                <span class="bdg {{ $m->health === 'CONNECTED' ? 'ok' : ($m->health === 'FAILED' ? 'wn' : '') }}">
                    {{ $m->health === 'CONNECTED' ? 'مُتحقَّق' : ($m->health === 'FAILED' ? 'فشل آخرُ فحص' : 'لم يُفحَص') }}
                </span>
                @if ($m->last_error)<span class="mut">{{ $m->last_error }}</span>@endif
            </div>

            {{-- **شرطُ العرضِ = شرطُ الباب** (W8): ما يُصَدُّ ٤٠٣ لا يُعرَض زرّاً --}}
            @if ($manage ?? true)
            @php($deps = \App\Support\Ai\Catalog\AiModelLifecycle::dependencies($m))
            <div class="pv-do">
                <form method="POST" action="{{ route('ai.models.toggle', $m) }}">@csrf
                    <input type="hidden" name="enabled" value="{{ $m->enabled ? 0 : 1 }}">
                    <button class="btn sm">{{ $m->enabled ? '⏸️ تعطيل' : '▶️ تفعيل' }}</button>
                </form>

                {{-- **الإزالةُ تُعرَض دائماً** — وما يمنعها يُقال بالاسمِ لا يُخفى الزرّ.
                     فزرٌّ غائبٌ يُقرَأ «لا يمكن أبداً»، والحقيقةُ «ليس قبل أن تفكّ كذا». --}}
                @if ($deps['removable'])
                    <form method="POST" action="{{ route('ai.models.destroy', $m) }}"
                          data-confirm-native="يُلغى نشرُ النموذجِ عند البوّابةِ ثمّ يُزال من Hub. أتتابع؟">
                        @csrf @method('DELETE')
                        <button class="btn sm danger">🗑️ إزالة</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('ai.models.unlink', $m) }}">@csrf
                        <button class="btn sm">🔓 فكُّ الارتباط</button>
                    </form>
                @endif
            </div>

            @if (! $deps['removable'])
                <div class="sub mut">
                    <b>ما يمنع الإزالة:</b>
                    @foreach ($deps['blocking'] as $b)
                        <div>• {!! e(str_replace('**', '', (string) $b['label'])) !!} —
                            <span class="mut">{{ $b['hint'] }}</span></div>
                    @endforeach
                </div>
            @endif
            @foreach ($deps['notes'] as $n)
                <div class="sub mut">ℹ️ {{ $n }}</div>
            @endforeach

            <details>
                <summary class="mut">⚙️ تهيئة</summary>
                <form method="POST" action="{{ route('ai.models.configure', $m) }}" class="grid">@csrf
                    <label><span>الاسم المعروض</span>
                        <input type="text" name="display_name" maxlength="300" value="{{ $m->display_name }}"></label>
                    <label><span>الأولويّة</span>
                        <input type="number" name="priority" value="{{ $m->priority }}"></label>
                    <label><span>العائلة</span>
                        <input type="text" name="family" maxlength="120" class="ltr" value="{{ $m->family }}"></label>
                    <label><span>الإصدار</span>
                        <input type="text" name="version" maxlength="80" class="ltr" value="{{ $m->version }}"></label>
                    <label><span>وسوم</span>
                        <input type="text" name="tags" maxlength="300" value="{{ implode(',', (array) $m->tags) }}">
                        <small class="mut">مفصولةٌ بفاصلة.</small></label>
                    @if (\App\Support\Ai\Privacy\OutboundPolicy::ready())
                    <label class="fld"><span>أعلى درجة تُرسَل إليه</span>
                        <select name="max_classification">
                            <option value="provider">كسقف المزوّد</option>
                            @foreach (\App\Support\Ai\Privacy\Classification::LABELS as $k => $l)
                                <option value="{{ $k }}" @selected($m->max_classification === $k)>{{ $l }}</option>
                            @endforeach
                        </select>
                        <small class="mut">الأدنى من سقفه وسقف المزوّد هو الذي يسري. <a href="{{ route('ai.levels') }}">ما في كل درجة</a></small></label>
                    @endif
                    <div><button class="btn sm">💾 احفظ التهيئة</button></div>
                </form>
            </details>

            {{-- ═══ الفواحص B · C · D · E — والمدفوعةُ تُعلَن ولا تُخفى ═══ --}}
            <details>
                <summary class="mut">🧪 الفحوص</summary>
                <div class="sub mut">
                    <b>C</b> مجّانيّ · <b>B</b> و<b>D</b> و<b>E</b> <b>تُنفق رصيداً</b> ولا تُنفَّذ إلّا بإقرارٍ صريح.
                    والمستوى <b>A</b> في زرِّ «اختبار الاتصال» بمركزِ الذكاء.
                </div>
                @if ($m->last_probe_at)
                    <div class="sub">
                        <span class="bdg {{ $m->health === 'CONNECTED' ? 'ok' : ($m->health === 'FAILED' ? 'wn' : '') }}">{{ $m->health }}</span>
                        <span class="mut">{{ $m->last_probe_at }}{{ $m->last_latency_ms ? ' · ' . $m->last_latency_ms . ' مللي' : '' }}</span>
                        @if ($m->last_error)<span class="mut">{{ $m->last_error }}</span>@endif
                    </div>
                @endif

                {{-- **B على صفِّ النموذجِ** — فالبوّابةُ تختبر (اعتماداً × نموذجاً)
                     ولا مسارَ فيها يختبر اعتماداً مجرّداً، والاسمُ المُرسَل هو
                     اسمُ النموذجِ **عند المزوّد** لا اسمُه في Hub. --}}
                @if (trim((string) $m->upstream_model) !== '')
                <form method="POST" action="{{ route('ai.models.probe', $m) }}" class="grid">@csrf
                    <input type="hidden" name="level" value="B">
                    <label><span>الوضع</span>
                        <select name="mode">
                            <option value="chat">محادثة</option>
                            <option value="embedding">تضمين</option>
                        </select></label>
                    <label>
                        <input type="checkbox" name="ack" value="1">
                        <b>أُقِرُّ بأنّ هذا الفحصَ يُنفق رصيداً</b> — يُختبر قبولُ المزوّدِ
                        لاعتمادِنا على <span class="mono ltr">{{ $m->upstream_model }}</span>.
                    </label>
                    <div><button class="btn sm">💸 B — قبولُ المزوّدِ لاعتمادِنا</button></div>
                </form>
                @else
                    <div class="sub mut">
                        لا اسمَ لهذا النموذجِ عند المزوّد — و<b>B</b> يلزمه ذلك الاسمُ لا اسمَ Hub.
                    </div>
                @endif

                <form method="POST" action="{{ route('ai.models.probe', $m) }}" class="grid">@csrf
                    <input type="hidden" name="level" value="C">
                    <div><button class="btn sm">🧪 C — مُسجَّلٌ وقابلٌ للبلوغ <span class="mut">(كلفةٌ صفر)</span></button></div>
                </form>

                <form method="POST" action="{{ route('ai.models.probe', $m) }}" class="grid">@csrf
                    <input type="hidden" name="level" value="D">
                    <label>
                        <input type="checkbox" name="ack" value="1">
                        <b>أُقِرُّ بأنّ هذا الفحصَ يُنفق رصيداً</b> — توليدٌ أدنى بسقفِ
                        {{ \App\Support\Ai\Catalog\AiProbes::MAX_OUTPUT_TOKENS }} رمزاً.
                    </label>
                    <div><button class="btn sm">💸 D — توليدٌ أدنى</button></div>
                </form>

                <form method="POST" action="{{ route('ai.models.probe', $m) }}" class="grid">@csrf
                    <input type="hidden" name="level" value="E">
                    <label><span>القدرة</span>
                        <select name="capability">
                            @foreach (\App\Support\Ai\Catalog\AiProbes::PROBABLE as $cap)
                                <option value="{{ $cap }}">{{ $cap }}</option>
                            @endforeach
                        </select></label>
                    <label>
                        <input type="checkbox" name="ack" value="1">
                        <b>أُقِرُّ بالكلفة</b> — والناجحُ وحدَه يكتب <span class="mono ltr">verified</span>،
                        والفاشلُ <b>لا يُثبِت النفي</b>.
                    </label>
                    <div><button class="btn sm">💸 E — إثباتُ قدرة</button></div>
                </form>
            </details>

            <details>
                <summary class="mut">✋ تجاوزٌ يدويٌّ لحقيقة</summary>
                <div class="sub mut">يُوسَم <span class="mono ltr">hub_override</span> ويعلو كلَّ تحديثٍ من البوّابة.</div>
                <form method="POST" action="{{ route('ai.models.override', $m) }}" class="grid">@csrf
                    <label><span>المجموعة</span>
                        <select name="group">
                            <option value="capabilities">القدرات</option>
                            <option value="params">الوسائط</option>
                            <option value="limits">الحدود</option>
                            <option value="pricing">الأسعار</option>
                        </select></label>
                    <label><span>الحقيقة</span>
                        <input type="text" name="key" class="ltr" maxlength="60" placeholder="vision"></label>
                    <label><span>القيمة</span>
                        <input type="text" name="value" class="ltr" placeholder="1 / 0 / رقم"></label>
                    <div><button class="btn sm">✋ سجّل التجاوز</button></div>
                </form>
            </details>
            @endif
        </article>
    @empty
        {{-- **والفراغُ يُعطي البابَ لا الوصف** (عطبُ ما بعد الحذف): من حذف
             آخرَ نموذجٍ له يقف هنا، وأقربُ زرٍّ إليه يقرأ سجلَّ البوّابةِ وحدَه
             — وهو فارغٌ بالضرورةِ بعد الحذف. فيُقرَأ الفراغُ عطلاً. --}}
        <div class="empty">
            <b>لا نموذجَ مُسجَّلٌ بعد.</b>
            <div class="sub">
                <b>والكتالوجُ ما زال كاملاً</b> — فعددُ ما سجّلناه لا يُنقِص منه شيئاً.
            </div>
            @if ($manage ?? true)
                <div>
                    <a class="btn sm" href="{{ route('ai.models.browse', $provider) }}">🔍 تصفَّح الكتالوجَ وأضِف نموذجاً</a>
                </div>
            @endif
        </div>
    @endforelse
</div>

@endsection
