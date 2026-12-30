@extends('layouts.app')
@section('title', 'إعدادات بوّابة الذكاء الاصطناعي')
@section('content')

<div class="tk-top"><h2>إعدادُ البوّابة</h2><p>مركز الذكاء الاصطناعي يبلغ النماذجَ عبر بوّابةٍ على خادمِ Hub نفسِه</p>
    @if ($configured)
        <form method="POST" action="{{ route('ai.test') }}">@csrf
            <button class="btn p sm">🔌 اختبار الاتصال</button>
        </form>
    @endif
</div>

@include('ai._sections')

{{-- ═══ حالةُ التشغيل — **أربعُ درجاتٍ لا درجتان** ═══
     وجودُ عنوانٍ ومفتاحٍ يعني «مهيّأٌ ولم يُختبر» لا «يعمل». ونجاحُ الفحصِ يعني
     أنّ البوّابةَ تردّ وتقبل المفتاحَ — **ولا يعني** أنّ نموذجاً ولّد إجابة. --}}
<div class="ai-wire">
    <div class="end"><b>Hub</b><span>هذا الخادم</span></div>
    <div class="cable {{ $configured && $probeOk ? ($enabled ? 'live' : 'idle') : 'cut' }}">
        @if (! $configured)<b>غير مهيّأة</b><span>{{ $whyNot }}</span>
        @elseif (! $probeOk)<b>مهيّأة ولم تُختبر</b><span>الإعدادُ محفوظٌ — <b>ولا دليلَ أنّ البوّابةَ تردّ</b>. اختبر الاتصال.</span>
        @elseif (! $enabled)<b>الفحصُ ناجحٌ والتكاملُ مطفأ</b><span>لا طلبَ يُرسَل حتّى يُفعَّل</span>
        @else<b>الفحصُ ناجحٌ والتكاملُ مُشغَّل</b><span>{{ $probedAt ? 'آخر فحص: ' . $probedAt : '' }}</span>@endif
    </div>
    <div class="end"><b class="mono ltr">{{ $url ?: '—' }}</b><span>عنوان البوّابة{{ $port ? ' · منفذٌ معتمَد ' . $port : '' }}</span></div>
    {{-- الدرجةُ الرابعة: توليدٌ فعليّ — لا يُدَّعى قبل المرحلة ٢ --}}
    <div class="cable {{ $genOk ? 'live' : 'cut' }}"><b>{{ $genOk ? 'توليدٌ تحقّق' : 'التوليدُ لم يُختبر' }}</b>
        <span>{{ $genOk ? 'وُلِّدت إجابةٌ فعليّةٌ من نموذج' : 'يُختبَر في المرحلة ٢ — فحصُ الاتصالِ لا يُغني عنه' }}</span></div>
    <div class="end"><b>النماذج</b><span>مفتاح الإدارة <span class="mono ltr">{{ $keyMask ?: '—' }}</span> {{ $hasKey ? '(محفوظٌ مشفّراً)' : '(غير محفوظ)' }}</span></div>
</div>
@if ($configured && ! $loopback)
    <div class="tk-note wn"><b>عنوانٌ غيرُ محلّيّ.</b> البوّابةُ تحمل مفاتيحَ المزوّدين — يُنصَح بإبقائها على 127.0.0.1</div>
@endif

@if ($configured && ! $probeOk && $enabled)
    <div class="tk-note wn">
        <b>⚠️ التكاملُ مُفعَّلٌ ولم ينجح فحصُ اتصالٍ على هذا الإعداد.</b>
        <div class="sub">أيُّ تغييرٍ للعنوانِ أو المفتاحِ يُبطل نتيجةَ الفحصِ السابقةَ تلقائيّاً — فأعد الاختبار.</div>
    </div>
@endif

{{-- نتيجةُ آخرِ فحصٍ إن وُجدت — ولا يُطلَق الفحصُ مع فتحِ الصفحة --}}
@if (! empty($probe))
    <div class="ai-last">
        <h3>نتيجةُ آخرِ فحص</h3>
        <div class="sub">{{ \App\Support\Ops\ConnectionProbe::line($probe) }}</div>
        @if (($probe['detail']['models'] ?? null) !== null)
            <div class="sub">نماذجُ مُعلَنةٌ في البوّابة:
                <b>{{ $probe['detail']['models'] }}</b>
                @if ((int) $probe['detail']['models'] === 0)
                    — البوّابةُ تعمل ولم يُربَط بها مزوّدٌ بعد (المرحلة ٢)
                @endif
            </div>
        @endif
    </div>
@endif

{{-- ═══ إعدادُ البوّابة ═══ --}}
<div class="ai-form">
    <h3>العنوانُ والمفتاح</h3>
    <div class="tk-hint">
        البوّابةُ عمليّةٌ مستقلّةٌ تعمل بجوارِ Hub على الخادمِ نفسِه — راجع
        <code class="mono ltr">deploy/litellm/README.md</code>. وقبل التنصيب شغّل
        <code class="mono ltr">bash deploy/litellm/preflight.sh</code> على الخادم.
    </div>

    <form method="POST" action="{{ route('ai.save') }}">
        @csrf
        <div class="grid2">
            <label>عنوان البوّابة<br>
                <input type="url" name="url" class="inp ltr" dir="ltr"
                       value="{{ old('url', $url) }}" placeholder="http://127.0.0.1:4000">
                <span class="sub">المتوقَّع محلّيّ — لا نطاقٌ عامّ.</span>
                @error('url')<span class="sub">{{ $message }}</span>@enderror
            </label>

            <label>مفتاح الإدارة<br>
                <input type="password" name="key" class="inp ltr" dir="ltr"
                       autocomplete="new-password" placeholder="{{ $hasKey ? 'محفوظٌ — اتركه فارغاً لإبقائه' : 'sk-…' }}">
                <span class="sub">يُحفَظ مشفّراً ولا يُعرَض ثانيةً. الفارغُ يُبقي المحفوظ.</span>
                @error('key')<span class="sub">{{ $message }}</span>@enderror
            </label>

            <label>مهلة الاتصال (ثانية)<br>
                <input type="number" name="timeout_connect" class="inp" min="1" max="30"
                       value="{{ old('timeout_connect', $timeouts['connect']) }}">
            </label>

            <label>مهلة القراءة (ثانية)<br>
                <input type="number" name="timeout_read" class="inp" min="1" max="300"
                       value="{{ old('timeout_read', $timeouts['read']) }}">
            </label>
        </div>

        <label class="chip" for="ai-enabled">
            <input type="checkbox" id="ai-enabled" name="enabled" value="1" @checked(old('enabled', $enabled))>
            تفعيلُ التكامل
        </label>
        <div class="sub">لا يُفعَّل إلّا بعد نجاحِ اختبارِ الاتصال — وإلّا فأوّلُ طلبٍ يفشل.</div>

        <div>
            <button class="btn p">💾 حفظ</button>
        </div>
    </form>

    @if ($hasKey)
        <form method="POST" action="{{ route('ai.forget') }}"
              data-confirm-native="سيُمسح مفتاحُ الإدارة ويُطفأ التكامل. متابعة؟">
            @csrf
            <button class="btn ghost sm">🗑️ مسحُ المفتاح وإطفاءُ التكامل</button>
        </form>
    @endif
</div>

{{-- ═══ أقسامُ المراحلِ القادمة — تُعرَض ولا يُوعَد بها زرٌّ لا يعمل ═══ --}}
<details class="tk-more"><summary>ما لم يُنفَّذ بعد</summary>
    <div>
        تُعرَض هذه الأقسامُ لتُعرَف خريطةُ الطريق — <b>وبلا أزرارٍ</b>، فزرٌّ لا
        يفعل شيئاً أسوأُ من غيابِه.
    </div>
    <table class="tbl">
        <thead><tr><th>القسم</th><th>ماذا سيقدّم</th><th>المرحلة</th></tr></thead>
        <tbody>
            <tr><td>المزوّدون والحسابات</td>
                <td>متطلّباتُ كلِّ مزوّدٍ، وإدخالُ اعتمادِه من هذه الواجهة، واختبارُ ربطِه</td>
                <td><span class="bdg">٢</span></td></tr>
            <tr><td>كتالوج النماذج</td>
                <td>النماذجُ وقدراتُها وحدودُها، وحالتُها: في الكتالوج · يحتاج ربطاً · مربوط · اختُبر · متاحٌ لك · متعذّر</td>
                <td><span class="bdg">٢</span></td></tr>
            <tr><td>مساعد Hub («اسأل Hub»)</td>
                <td>محادثةٌ تقرأ المشاريعَ والمهامَّ <b>بصلاحيّةِ صاحبِها</b> وتذكر مصادرَ إجابتِها</td>
                <td><span class="bdg">٣</span></td></tr>
            <tr><td>سياساتُ الاختيارِ والبدائل</td>
                <td>نموذجٌ أساسيٌّ وبدائلُ مرتّبة، بأسبابٍ مفرّقة: رصيد · معدّل · تعطّل · سياق · اعتماد</td>
                <td><span class="bdg">٤</span></td></tr>
            <tr><td>الاستهلاكُ والحدود</td>
                <td>ما أُنفق، وحدودُ الاستخدامِ والتكلفة ومراقبتُها</td>
                <td><span class="bdg">٤</span></td></tr>
        </tbody>
    </table>
</details>
@endsection
