@extends('layouts.app')
@section('title', 'إعدادات النظام')
@section('content')
@include('partials.pagehead', ['icon' => '⚙️', 'title' => 'إعدادات النظام', 'crumb' => 'النظام',
    'sub' => 'كل مفتاحٍ بأثره الحقيقي وافتراضيه وما ينكسر إن ضُبط خطأً — تسري فور الحفظ'])

@php
    $keyCount  = $dash['total'];

    // (WP-9.1 · spec §7.3) تسميةُ المصدر ونبرتُه — أربعةٌ لا خامسَ لها
    $srcLabel = ['default' => 'الافتراضي — لا صفَّ له', 'database' => 'مضبوط في القاعدة',
                 'environment' => 'مضبوط من البيئة', 'module' => 'تملكه شاشةٌ أخرى'];
    $srcTone  = ['default' => 'g', 'database' => 'ok', 'environment' => 'i', 'module' => 'i'];

    // (WP-9.2 · spec §7.6) بابُ الكتابة بلسانٍ يفهمه المشغّل لا برمزٍ في العمود
    $byLabel = ['screen' => 'من شاشة الإعدادات', 'messaging' => 'من مركز المراسلة',
                'odoo' => 'من مركز التكاملات ← أودو', 'n8n' => 'من مركز التكاملات ← n8n',
                'security' => 'من مركز الأمان', 'ops' => 'من مركز التشغيل',
                'cli' => 'من الطرفية (hub:set)', 'import' => 'من استيراد نسخة',
                'restore' => 'استعادةُ الافتراضي', 'demo' => 'من الوضع التجريبي'];
@endphp

{{-- (spec §7.2) لوحةُ حالِ الإعدادات — كلُّ رقمٍ من قارئه، على سكّة البطاقات الموحّدة --}}
<div class="st-dash">@include('partials.cc.kpis', ['items' => [
    ['label' => 'مفاتيحُ معروضة', 'value' => $dash['total'],
     'sub' => $dash['internal'] . ' مفتاحاً داخلياً تديره شاشاتُه'],
    ['label' => 'مُغيَّرٌ عن الافتراضي', 'value' => $dash['changed'],
     'tone' => $dash['changed'] ? 'wn' : 'ok', 'sub' => 'صفٌّ مكتوبٌ في القاعدة — بعد استثناء ما يبذره المنصِّب'],
    ['label' => 'عاليةُ الخطورة', 'value' => $dash['risky'], 'tone' => 'wn',
     'hint' => 'تصنيفٌ بعائلة المفتاح — هو نفسُه ما يجعل تعديلَه حدثاً أمنياً في التدقيق',
     'sub' => 'أمنٌ · مصادقةٌ · بريدٌ · أودو · سقفُ الرفع · مقاما أجر الساعة'],
    ['label' => 'أسرارٌ مضبوطة', 'value' => $dash['secrets'] . ' / ' . $dash['secrets_all'],
     'tone' => $dash['secrets'] ? 'ok' : 'g', 'sub' => 'تُخزَّن مشفَّرةً ولا تُعرض بعد الحفظ'],
    ['label' => 'تكاملاتٌ تنتظر إعدادها', 'value' => $dash['integrations'],
     'tone' => $dash['integrations'] ? 'wn' : 'ok', 'url' => route('integrations.index'),
     'sub' => 'حالتُها من مركز التكامل نفسِه'],
    ['label' => 'راياتُ تشغيلٍ مرفوعة', 'value' => $dash['flags'],
     'tone' => $dash['flags'] ? 'wn' : 'ok',
     'sub' => $dash['flags'] ? implode(' · ', array_column($dash['flags_on'], 'label')) : 'صيانة · تجريبي · قفلٌ · تجميدان — كلُّها منزَّلة'],
]])</div>

<div class="st">
<nav class="st-ix" aria-label="أقسام الإعدادات">
    <input class="inp" id="setq" type="search" placeholder="ابحث في الإعدادات بالاسم أو بالأثر أو بالمفتاح" aria-label="ابحث في الإعدادات" autocomplete="off">
    <label class="st-only"><input type="checkbox" id="setrisk"><span>عالية الخطورة فقط <b>{{ $dash['risky'] }}</b> من {{ $keyCount }}</span></label>
    <ul>
        @foreach ($groups as $gLabel => $items)
            @php $gc = collect($items)->filter(fn ($m, $k) => ($facts[$k]['stored'] ?? null) !== null)->count();
                $gw = collect($items)->filter(fn ($m, $k) => \App\Support\Platform\Settings::isHighRisk($k))->count(); @endphp
            <li><a href="#g{{ $loop->index }}" data-pane="g{{ $loop->index }}"><b>{{ $gLabel }}</b><small>{{ count($items) }} {{ count($items) > 10 || count($items) < 3 ? 'مفتاحاً' : 'مفاتيح' }}@if ($gc)، {{ $gc }} مضبوط@endif</small>@if ($gw)<em title="{{ $gw }} عالي الخطورة">{{ $gw }}</em>@endif</a></li>
        @endforeach
        <li class="st-sep"><a href="#runtimeflags" data-pane="runtimeflags"><b>رايات التشغيل</b><small>{{ $dash['flags'] ? $dash['flags'] . ' مرفوعة الآن' : 'كلها منزَّلة' }}</small></a></li>
        <li><a href="#odootest" data-pane="odootest"><b>اختبار أودو</b><small>جرّب الربط بعد حفظه</small></a></li>
        <li><a href="#transfer" data-pane="transfer"><b>نقل الإعدادات</b><small>تصدير واستيراد</small></a></li>
        <li><a href="#internal" data-pane="internal"><b>مفاتيح تديرها شاشاتها</b><small>{{ count($internal) }} مفتاحاً</small></a></li>
    </ul>
</nav>
<div class="st-main">
<p class="st-none" id="setnone" style="display:none">لا مفتاح يطابق بحثك. جرّب كلمةً من أثره، أو أوقف «عالية الخطورة فقط».</p>

@if (session('warn'))<div class="st-say">⚠️ {{ session('warn') }}</div>@endif
@if (session('err'))<div class="st-say bad">⛔ {{ session('err') }}</div>@endif

{{-- (WP-9.3 · §7.9) **أخطاءُ المجموعات** فوق النموذج لا تحت حقلٍ واحد: قاعدةٌ
     لا تخصّ مفتاحاً بعينه بل ما لا يصحّ **وحدَه** — خادمُ بريدٍ بلا مستخدم،
     ورابطُ أودو بلا قاعدة، وبدايةُ دوامٍ بعد الوضع الصارم. ومعها القارئُ الذي
     يجعلها قاعدةً لا رأياً. --}}
@php $depErrors = collect(\App\Support\Platform\Settings::DEPENDS)->keys()->filter(fn ($g) => $errors->has($g)); @endphp
@if ($depErrors->isNotEmpty())
    <div class="st-say bad">
        <h3>⛔ لم يُحفظ شيء — مجموعةٌ لا تصحّ نصفَ مضبوطة</h3>
        <ul>
            @foreach ($depErrors as $g)
                <li>{{ $errors->first($g) }}
                    <div class="mono ltr">{{ \App\Support\Platform\Settings::DEPENDS[$g]['why'] }}</div></li>
            @endforeach
        </ul>
    </div>
@endif

{{-- (WP-9.3 · §7.7 · §18) **بطاقةُ المعاينة**: «من ماذا إلى ماذا» لكل مفتاحٍ
     يتبدّل فعلاً، وعاليةُ الخطورة أولاً وموسومة — ولم يُكتب شيءٌ بعد. والتأكيدُ
     على سكّة `data-confirm` القائمة، والحمولةُ في الجلسة فلا يُعاد رسمُ سرٍّ في
     حقلٍ مخفيّ. ولا قيمةَ سرٍّ هنا إطلاقاً: «مضبوط/غير مضبوط» وبصمةٌ لا نصّ. --}}
@if (! empty($preview))
    <div class="st-prev" id="setprev">
        <h3>معاينةُ ما سيتغيّر <small>لم يُكتب شيءٌ بعد</small></h3>
        @if (empty($preview['rows']))
            <p class="sub">لا تغيير — كلُّ ما أُرسل يطابق القيمةَ السارية، فلا شيءَ يُطبَّق.</p>
        @else
            <p class="sub">{{ count($preview['rows']) }} مفتاحاً سيتبدّل@if (! empty($preview['risky']))، منها
                <b>{{ $preview['risky'] }}</b> عاليةُ الخطورة (أمنٌ أو مصادقةٌ أو بريدٌ أو أودو أو سقفُ الرفع أو أجرُ الساعة)@endif.</p>
            {{-- الترتيبُ من المتحكّم: الخطرُ أولاً ثم المفتاح --}}
            <ul class="st-diff">
                @foreach ($preview['rows'] as $row)
                    <li class="{{ $row['risky'] ? 'hot' : '' }}"><b>{{ $row['label'] }}</b><small class="mono ltr">{{ $row['key'] }}</small>
                        <span><del><bdi class="mono ltr">{{ $row['before'] }}</bdi></del><i aria-label="يصير">←</i><ins><bdi class="mono ltr">{{ $row['after'] }}</bdi></ins></span>
                        <em>{{ $row['risky'] ? '⚠️ عالي الخطورة' : 'عاديّ' }}@if ($row['secret']) 🔐 سرّ@endif</em>@if (! empty($row['impact']))<b class="sub">{{ $row['impact']['text'] }}</b>@endif</li>
                @endforeach
            </ul>
        @endif
        <div class="crow" style="gap:8px;margin-top:10px;flex-wrap:wrap">
            @if (! empty($preview['rows']))
                <form method="POST" action="{{ route('settings.update') }}" class="inline">
                    @csrf<input type="hidden" name="_preview" value="1">
                    <button class="btn p" data-confirm="تطبيقُ {{ count($preview['rows']) }} تغييراً على إعدادات النظام@if (! empty($preview['risky'])) — منها {{ $preview['risky'] }} عاليةُ الخطورة@endif؟ تسري فور الحفظ.">✅ طبّق هذه التغييرات</button>
                </form>
            @endif
            <form method="POST" action="{{ route('settings.preview') }}" class="inline">
                @csrf<input type="hidden" name="drop" value="1">
                <button class="btn ghost">✕ اصرف النظر</button>
            </form>
            <span class="sub">المعاينةُ لا ترفع الشعار: الصورةُ تُحفظ من زر «حفظ كل الإعدادات» مباشرةً.</span>
        </div>
    </div>
@endif

<form method="POST" action="{{ route('settings.update') }}" enctype="multipart/form-data" class="lx-form">
    @csrf
    @foreach ($groups as $gLabel => $items)
        @php
            $gi = $loop->index;
            // (WP-9.3) لا يُعرض زرُّ استعادةٍ إلا لما له **صفٌّ مكتوب**: مفتاحٌ بلا
            // صفٍّ على افتراضيّه أصلاً، وزرٌّ لا يفعل شيئاً وعدٌ كاذب.
            $gRestorable = collect($items)->filter(fn ($m, $k) => empty($m['readonly'])
                && ($facts[$k]['stored'] ?? null) !== null)->count();
        @endphp
        <section class="setgrp st-pane" id="g{{ $gi }}">
            <header class="st-gh">
                <h3>{{ $gLabel }}</h3>
                @if ($gRestorable)
                    {{-- زرٌّ يشير إلى نموذجٍ خارجَ نموذج الحفظ (‏`form=`): النماذجُ
                         لا تتداخل في HTML، وسكّةُ `data-confirm` تلتقط الزرَّ بسمته. --}}
                    <button class="btn ghost sm" type="submit" form="rstg{{ $gi }}"
                            data-confirm="استعادةُ افتراضيّ المجموعة «{{ $gLabel }}» ({{ $gRestorable }} مفتاحاً مضبوطاً)؟ تُكتب القيمُ الافتراضية صراحةً وتسري فوراً.">↺ استعادة افتراضي المجموعة</button>
                @endif
            </header>
            @foreach ($items as $key => $meta)
                @php
                    $input = str_replace('.', '_', $key);
                    $type  = ! empty($meta['sensitive']) ? 'pass' : ($meta['type'] ?? 'text');   // السرُّ لا يُرسَم حقلاً ظاهراً
                    // القيمة قد تعود مركّبة (عمود value مصبوبٌ array والمنصِّب يبذر خرائط)
                    // والمربّعُ الذي أُطفئ لا يصل في الطلب: علامةُ الإرسال تقول إنه أُطفئ، فلا يعود مشتعلاً
                    $sent  = old($input . '__sent') !== null;
                    $val   = \App\Http\Controllers\Web\SettingController::displayValue(old($input, $sent ? '' : ($values[$key] ?? '')));
                    // ما لم يُضبط يُرسَم بما يسري: كان المفعَّلُ افتراضاً يُرسَم مطفأً، فيُطفئه أوّلُ حفظٍ للصفحة ولو لم يُمسّ
                    $on    = in_array($val === '' && ! $sent ? ($facts[$key]['effective'] ?? '') : $val, ['1', 1, true], true);
                    $risky = trim((string) ($meta['risk'] ?? '')) !== '';
                    $hay   = $key . ' ' . ($meta['label'] ?? '') . ' ' . ($meta['effect'] ?? '') . ' ' . ($meta['risk'] ?? '');
                    // (WP-9.1) «ما افتراضيّه؟ ما الساري؟ من أين؟» — ولا قيمةَ بيئةٍ ولا سرٍّ هنا
                    $fact  = $facts[$key] ?? null;
                    // (WP-9.2) «من غيّره آخر مرة ومتى؟» — من التاريخ أو ارتداداً من التدقيق
                    $last  = $lastBy[$key] ?? null;
                    // الفارغُ يقول ما يسري الآن: افتراضيُّه في مكانه (ولا افتراضيَّ لسرّ)
                    $ph    = $fact && ! $fact['sensitive'] && is_scalar($fact['default'] ?? '') ? (string) $fact['default'] : '';
                @endphp
                {{-- (WP-10.3) مرساةُ المفتاح: البحثُ العابر يدلّ على `settings.edit#<key>`
                     — ورابطٌ لا هدفَ له وعدٌ كاذب، فالصفُّ يحمل مفتاحَه معرّفاً له. --}}
                @php $hot = \App\Support\Platform\Settings::isHighRisk($key); @endphp
                <div class="setrow {{ $hot ? 'hot' : '' }}" id="{{ $key }}" data-q="{{ mb_strtolower($hay) }}" data-risk="{{ $hot ? 1 : 0 }}">
                    <div class="st-nm">
                        <b>{{ $meta['label'] ?? $key }}</b>@if ($hot)<i title="عالي الخطورة: اقرأ التحذير قبل تغييره">⚠️<span class="vh"> عالي الخطورة</span></i>@endif
                        <p>{{ str_replace('**', '', $meta['effect'] ?? '') }}</p>
                    </div>
                    <div class="st-ctl">
                        @if (! empty($meta['readonly']))
                            {{-- (WP-9.4 · §7.13) رايةٌ تملكها شاشةٌ أخرى: حالةٌ ورابطٌ لا
                                 مفتاحُ تبديل. مفتاحان لرايةٍ واحدة يعني أنّ أحدَهما يعمل
                                 بلا تأكيدِ الهوية والرسالةِ والأثر التي بُنيت في شاشتها. --}}
                            <span class="bdg {{ $on ? 'wn' : 'ok' }}">{{ $on ? 'مرفوعة الآن' : 'منزَّلة' }}</span>
                            @if (! empty($meta['owner_route']) && \Illuminate\Support\Facades\Route::has($meta['owner_route']))
                                <a class="btn ghost sm" href="{{ route($meta['owner_route']) }}">↗ بدّلها من شاشتها</a>
                            @endif
                        @elseif ($type === 'color')
                            <input type="color" name="{{ $input }}" value="{{ $val ?: '#0E7C66' }}"
                                   class="st-col" aria-label="{{ $meta['label'] ?? $key }}">
                        @elseif ($type === 'onoff')
                            {{-- علامة «أُرسلت»: المربع المطفأ لا يصل في الطلب، فبغيرها لا
                                 يُفرَّق بين إطفاءٍ مقصود وشاشةٍ لم تُرسَل أصلاً --}}
                            <input type="hidden" name="{{ $input }}__sent" value="1">
                            <label class="st-sw">
                                <input type="checkbox" name="{{ $input }}" value="1" aria-label="{{ $meta['label'] ?? $key }}" @checked($on)>
                                <span></span>
                            </label>
                        @elseif ($type === 'img')
                            @if ($val)
                                <div class="st-img">
                                    <img src="{{ asset('storage/' . $val) }}" alt="الشعار الحالي">
                                    <label class="sub pointer"><input type="checkbox" name="{{ $input }}_clear" value="1"> إزالة الشعار</label>
                                </div>
                            @endif
                            <input aria-label="{{ $meta['label'] ?? $key }}" class="inp" type="file" name="{{ $input }}" accept="image/*">
                        @elseif ($type === 'number')
                            <input type="number" step="any" name="{{ $input }}" value="{{ $val }}" placeholder="{{ $ph }}" class="inp ltr st-num" aria-label="{{ $meta['label'] ?? $key }}">
                        @elseif ($type === 'pass')
                            <input aria-label="{{ $meta['label'] ?? $key }}" class="inp ltr" type="password" name="{{ $input }}" autocomplete="new-password"
                                   placeholder="{{ $val ? '•••••••• محفوظ — اتركه فارغاً للإبقاء عليه' : 'غير مضبوط' }}">
                        @elseif ($type === 'ta')
                            <textarea aria-label="{{ $meta['label'] ?? $key }}" class="inp ltr mono" name="{{ $input }}" rows="4" dir="ltr">{{ $val }}</textarea>
                        @else
                            <input aria-label="{{ $meta['label'] ?? $key }}" class="inp{{ empty($meta['ltr']) ? '' : ' ltr' }}" name="{{ $input }}" value="{{ $val }}" placeholder="{{ $ph }}">
                        @endif
                        @error($input)<div class="ferr">{{ $message }}</div>@enderror
                    </div>
                    <details class="st-more"><summary>{{ ($fact['stored'] ?? null) !== null ? 'مضبوط' : 'على افتراضيّه' }}<span class="vh"> — تفاصيل {{ $meta['label'] ?? $key }}</span></summary>
                      <div class="st-inf">
                        @if ($risky)
                            <div class="st-risk"><b>⚠️ ما ينكسر:</b> {{ str_replace('**', '', $meta['risk']) }}</div>
                        @endif
                        <div class="st-tags"><bdi class="mono ltr">{{ $key }}</bdi>
                        {{-- الافتراضيُّ **الآليّ** (القيمة التي تسقط إليها الشيفرة)، ونثرُ `def` شرحاً له --}}
                        <span class="bdg" @if (! empty($meta['def'])) title="{{ $meta['def'] }}" @endif>الافتراضي:
                            @if ($fact && $fact['sensitive'])
                                <span class="sub">سرٌّ — لا يُعرض</span>
                            @else
                                <bdi class="mono ltr">{{ ($fact['default'] ?? '') === '' || $fact === null ? '—' : $fact['default'] }}</bdi>
                            @endif
                        </span>

                        @if ($fact)
                            <span class="bdg {{ $srcTone[$fact['source']] ?? 'g' }}">
                                {{ $srcLabel[$fact['source']] ?? $fact['source'] }}@if ($fact['source'] === 'environment' && $fact['env_key'])<bdi class="mono ltr">&nbsp;{{ $fact['env_key'] }}</bdi>@endif</span>

                            @if ($fact['sensitive'])
                                <span class="bdg {{ $fact['stored'] ? 'ok' : 'g' }}">{{ $fact['stored'] ? '🔐 مضبوط' : '🔓 غير مضبوط' }}</span>
                            @endif

                            @if (! empty($fact['owner_route']) && \Illuminate\Support\Facades\Route::has($fact['owner_route']))
                                <a class="btn ghost sm" href="{{ route($fact['owner_route']) }}">↗ يُدار من شاشته</a>
                            @endif
                        @endif

                        @if (! empty($meta['scope']))<span class="bdg g" title="سطحُ السريان">النطاق: {{ $meta['scope'] === 'web' ? 'الواجهة فقط — لا وسيط على API' : $meta['scope'] }}</span>@endif
                        @if (! empty($meta['restart']))<span class="bdg wn" title="لا أثرَ رجعيّاً على ما هو قائم">يُقرأ عند الإقلاع</span>@endif

                        @if (! empty($meta['where']))
                            <span class="sub mono ltr" style="font-size:11px" title="أين يسري في الشيفرة">{{ $meta['where'] }}</span>
                        @endif
                        </div>
                    {{-- (spec §7.6 · §48) «من غيّره آخر مرة؟» — من `setting_changes`،
                         أو ارتداداً من قيد التدقيق للمفاتيح التي غُيّرت قبل الجدول. --}}
                    @if ($last)
                        <div>🕒 <b>آخر تعديل:</b>
                            {{ $last['user'] ?? 'بلا مستخدم (أمرُ طرفيةٍ أو مجدول)' }}
                            · <span title="{{ $last['at'] }}">{{ \Illuminate\Support\Carbon::parse($last['at'])->diffForHumans() }}</span>
                            @if (! empty($last['source']))<span class="bdg g">{{ $byLabel[$last['source']] ?? $last['source'] }}</span>@endif
                            @if ($last['from'] === 'audit')<span class="bdg g" title="قيدٌ سابقٌ لجدول التاريخ — قُرئ من سجل التدقيق">من سجل التدقيق</span>@endif
                        </div>
                    @endif

                    @if ($fact && ! empty($fact['imposed']))
                        {{-- الأرضيةُ التي تفرضها الشيفرة: المكتوبُ ليس السارِيَ دائماً --}}
                        <div>🧱 <b>السارِي غيرُ المكتوب:</b> {{ $fact['imposed'] }}</div>
                    @endif
                    @if (! empty($meta['doc']))
                        <div>✅ <b>كيف تتحقّق:</b> {{ $meta['doc'] }}</div>
                    @endif

                        {{-- (WP-9.3 · §7.8) استعادةُ الافتراضي **تكتب** القيمة المُعلَنة ولا تحذف الصفّ: حذفُه يُعيد
                             إشعالَ حارسٍ افتراضيُّه مُشغَّل أطفأه المالكُ عمداً. ولا زرَّ لما لا صفَّ له. --}}
                        @if (empty($meta['readonly']) && ($fact['stored'] ?? null) !== null)
                            <button class="btn ghost xs" type="submit" form="rstk{{ $gi }}_{{ $input }}"
                                    data-confirm="استعادةُ «{{ $meta['label'] ?? $key }}» إلى افتراضيّه؟@if (\App\Support\Platform\Settings::isHighRisk($key)) مفتاحٌ عالي الخطورة — سيُطلَب تأكيدُ هويتك.@endif">↺ أعده إلى افتراضيّه</button>
                        @endif
                      </div>
                    </details>
                </div>
            @endforeach
        </section>
    @endforeach

    <div class="formfoot st-foot"><span id="setdirty" aria-live="polite"></span>
        <button class="btn p">حفظ كل الإعدادات</button>
        {{-- (WP-9.3 · §7.7) خطوةٌ جافّة: تعرض «من ماذا إلى ماذا» وتَسِم عاليَ
             الخطورة ولا تكتب حرفاً — ثم التطبيقُ فعلٌ ثانٍ بتأكيد. --}}
        <button class="btn ghost" formaction="{{ route('settings.preview') }}"
                formenctype="application/x-www-form-urlencoded">🔎 عايِن قبل الحفظ</button>
    </div>
</form>

{{-- (WP-9.3) نماذجُ الاستعادة **خارج** نموذج الحفظ: النماذجُ لا تتداخل في HTML،
     وأزرارُها في مواضعها تشير إليها بسمة `form` (وسكّةُ `data-confirm` تلتقط
     الزرَّ بسمته). ولا يُصدَر نموذجٌ إلا لمفتاحٍ له صفٌّ مكتوب. --}}
@foreach ($groups as $gLabel => $items)
    @php
        $gi = $loop->index;
        $gRestorable = collect($items)->filter(fn ($m, $k) => empty($m['readonly'])
            && ($facts[$k]['stored'] ?? null) !== null)->count();
    @endphp
    @if ($gRestorable)
        <form method="POST" action="{{ route('settings.restore') }}" id="rstg{{ $gi }}" hidden>
            @csrf<input type="hidden" name="group" value="{{ $gLabel }}">
        </form>
    @endif
    @foreach ($items as $key => $meta)
        @if (empty($meta['readonly']) && ($facts[$key]['stored'] ?? null) !== null)
            <form method="POST" action="{{ route('settings.restore') }}"
                  id="rstk{{ $gi }}_{{ str_replace('.', '_', $key) }}" hidden>
                @csrf<input type="hidden" name="key" value="{{ $key }}">
            </form>
        @endif
    @endforeach
@endforeach

<section class="st-pane" id="odootest">
    <header class="st-gh"><h3>اختبار اتصال أودو</h3></header>
    <p class="sub">بعد حفظ بيانات الربط الأربعة، جرّب الاتصال — وعند نجاحه تظهر بطاقة «أودو» في صفحات المشاريع والشركات والعملاء.</p>
    @error('odoo')<div class="ferr" style="margin:6px 0">{{ $message }}</div>@enderror
    <form method="POST" action="{{ route('settings.odoo.test') }}" style="margin-top:8px">
        @csrf<button class="btn sm">🔌 اختبار الاتصال الآن</button>
    </form>
</section>

<section class="st-pane" id="internal">
    <header class="st-gh"><h3>مفاتيح تديرها شاشاتها</h3></header>
    <p class="sub">يقرؤها النظام كما يقرأ ما فوق، لكن تحريرها يدوياً يفصل القيمة عن الشاشة التي تبنيها.</p>
    <ul class="st-own">
        {{-- المدخلُ يقبل شكلين: نصّاً حرّاً (السبب وحده) أو مصفوفةً {why, owner_route, sensitive} --}}
        @foreach ($internal as $k => $meta)
            <li><bdi class="mono ltr">{{ $k }}</bdi>@if (! empty($meta['sensitive'])) <span title="يُخزَّن مشفَّراً ولا يُعرض">🔐</span>@endif
                <p>{{ $meta['why'] ?? '' }}</p>
                @if (! empty($meta['owner_route']) && \Illuminate\Support\Facades\Route::has($meta['owner_route']))
                    <a href="{{ route($meta['owner_route'], $meta['owner_params'] ?? []) }}">{{ ($meta['owner_label'] ?? '') !== '' ? $meta['owner_label'] : 'افتحها' }}</a>
                @else
                    <small>أمرُ طرفيةٍ أو حالةٌ داخلية</small>
                @endif</li>
        @endforeach
    </ul>
    <p class="sub">ولأي مفتاحٍ من الطرفية: <span class="mono ltr">php artisan hub:set key value</span></p>
</section>

{{-- ── Control Plane: Phase 9 (WP-9.4) — لوحتان مستقلّتان في ملفَّيهما ── --}}
@include('settings.runtime_flags')
@include('settings.transfer')
</div></div>
<script src="{{ asset('js/pages-access.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
