@extends('layouts.app')
@section('title', 'الويبهوك الوارد')
@section('content')
<div class="hero">
    <div>
        <h2>📥 الويبهوك الوارد</h2>
        <div class="sub">
            أبوابٌ تدخل منها البياناتُ من n8n أو نموذجٍ أو خدمة، برابطٍ موقّع
        </div>
    </div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('integrations.index') }}">↪ مركز التكاملات</a>
</div>

{{-- #20 · رافعةُ اشتراطِ الختمِ الزمنيّ: تُقرأ الحالةُ قبل الإشعال --}}
@if ($requireTs)
    <div class="flash wn">⏱ اشتراطُ ترويسة
        <span class="mono ltr">X-Hub-Timestamp</span> <b>مشتعل</b> — كلُّ طلبٍ يصل نقطةً موقّعةً بلا ختمٍ زمنيٍّ يُرَدُّ بـ401.</div>
@elseif ($tsSummary['hooks_break'])
    <div class="flash">⏱ <b>{{ $tsSummary['hooks_break'] }}</b>
        من {{ $tsSummary['hooks'] }} نقطةً وصلها طلبٌ <b>بلا</b> ترويسة <span class="mono ltr">X-Hub-Timestamp</span>
        خلال {{ \App\Support\Security\HardeningReadiness::QUIET_DAYS }} يوماً — وهؤلاء وحدَهم مَن يتوقّف لو أُشعل
        <span class="mono ltr">security.inbound_require_timestamp</span>.
        @if ($tsSummary['hooks_unknown'])<br>و<b>{{ $tsSummary['hooks_unknown'] }}</b> لم يصلها طلبٌ بعدُ —
        فحالتُها <b>مجهولةٌ لا جاهزة</b>، ولا تُخمَّن.@endif</div>
@endif

{{-- ═ النقاط القائمة ═ --}}
<section class="tc-inlets">
@forelse ($hooks as $h)
    @php $tsRow = $ts[$h->id] ?? null; $evs = $events[$h->id] ?? collect(); @endphp
    <article class="{{ ! $h->enabled ? 't-g shut' : ($h->secret ? 't-ok' : 't-wn') }}">
        <div class="door" aria-hidden="true"><i></i></div>
        <div class="in">
            <h3>{{ $h->name }}
                <span class="bdg {{ $h->enabled ? 'ok' : 'wn' }}">{{ $h->enabled ? 'يعمل' : 'موقوف' }}</span>
                @if ($h->event)<span class="bdg mono ltr">{{ $h->event }}</span>@endif
                @if ($tsRow)
                    <span class="bdg {{ ['يتوقّف' => 'wn', 'جاهزة' => 'ok'][$tsRow['state']] ?? '' }}"
                          title="@if ($tsRow['state'] === 'يتوقّف')آخرُ طلبٍ بلا ختمٍ زمنيّ: {{ $tsRow['without'] }}@elseif ($tsRow['state'] === 'جاهزة')لا طلبَ بلا ختمٍ زمنيٍّ منذ {{ \App\Support\Security\HardeningReadiness::QUIET_DAYS }} يوماً@else لم يصلها طلبٌ يُرصَد بعد@endif">⏱ {{ $tsRow['state'] }}</span>
                @endif
            </h3>
            <p class="url mono ltr"><span>POST</span> {{ $h->url() }}</p>
            @if (session('newhook') === $h->id && $h->secret)
                <div class="once">🔐 سرُّ التوقيع (لن يظهر ثانيةً — انسخه الآن):
                    <b class="mono ltr">{{ $h->secret }}</b>
                    وقّع الحمولة: <span class="mono ltr">X-Hub-Signature: sha256=hmac_sha256(body, secret)</span></div>
            @elseif ($h->secret)
                <p>موقّع بـ HMAC — أرسل ترويسة <span class="mono ltr">X-Hub-Signature: sha256=…</span></p>
            @else
                <p class="t-wn"><span class="tc-lamp">بلا توقيع</span> أيّ من يعرف الرابط يستطيع الإرسال. احذفها وأنشئ موقّعةً للحساسة.</p>
            @endif
            @if ($evs->count())
                <details>
                    <summary>آخر {{ $evs->count() }} استقبالاً</summary>
                    <ul>
                        @foreach ($evs as $e)
                            <li><time class="mono">{{ \Illuminate\Support\Carbon::parse($e->created_at)->format('m-d H:i:s') }}</time><span class="mono ltr">{{ $e->ip }}</span><code class="mono ltr">{{ \Illuminate\Support\Str::limit((string) $e->payload, 120) }}</code></li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </div>
        <div class="side">
            <p><b>{{ number_format($h->hits) }}</b> طلباً<small>{{ $h->last_hit_at ? 'آخر استقبال ' . \Illuminate\Support\Carbon::parse($h->last_hit_at)->diffForHumans() : 'لم يستقبل بعد' }}</small></p>
            <div class="crow">
                <form method="POST" action="{{ route('hooks.toggle', $h->id) }}">@csrf
                    <button class="btn ghost xs">{{ $h->enabled ? '⏸ إيقاف' : '▶ تفعيل' }}</button></form>
                <form method="POST" action="{{ route('hooks.destroy', $h->id) }}" data-confirm-native="حذفُ النقطة وسجلّها؟">
                    @csrf @method('DELETE')
                    <button class="btn ghost xs danger">🗑 حذف</button></form>
            </div>
        </div>
    </article>
@empty
    <p class="tc-none">لا نقاطَ استقبالٍ بعد — أنشئ واحدةً أدناه، وانسخ رابطها إلى n8n أو أي خدمة لتُدخِل البيانات.</p>
@endforelse
</section>
<p class="tc-none">رسائل المتاجر وبوابات الدفع ليست من هنا: لكل مصدر عنوان رسائله على صفحته في <a href="{{ route('connect.index') }}">الموصلات</a>.</p>

<section class="tc-form">
    <h3>نقطةُ استقبالٍ جديدة</h3>
    <form method="POST" action="{{ route('hooks.store') }}">
        @csrf
        <label>الاسم<input class="inp" name="name" required maxlength="190" placeholder="استقبال من n8n / نموذج الموقع"></label>
        <label>اسم الحدث (اختياري)<input class="inp ltr" name="event" maxlength="120" dir="ltr" placeholder="lead.created" title="يُعاد في الرد ويُصنّف الحمولة"></label>
        <label class="chk"><input type="checkbox" name="signed" value="1" checked> توقيع HMAC (مُستحسَن)</label>
        <button class="btn p">إنشاء النقطة</button>
    </form>
</section>

{{-- ═ الدليل ═ --}}
<section class="tc-plain">
    <h3>كيف تُرسِل؟</h3>
    <ol class="tc-way">
        <li><b>انسخ رابطَ النقطة</b><span>من بابها أعلاه</span></li>
        <li><b>أرسل POST بجسمٍ JSON</b><span>كما في المثال</span></li>
        <li><b>وقّع الجسمَ الخام</b><span class="mono ltr">X-Hub-Signature: sha256=&lt;hmac&gt;</span></li>
        <li><b>أضِف الختمَ الزمنيّ</b><span class="mono ltr">X-Hub-Timestamp: &lt;unix&gt;</span></li>
        <li><b>اقرأ الرد</b><span class="mono ltr">{"ok":true,...}</span></li>
    </ol>
    <pre class="tc-pre mono ltr">curl -X POST '{{ $hooks->first()?->url() ?? url('/hook/TOKEN') }}' \
  -H 'Content-Type: application/json' \
  -d '{"name":"عميل جديد","value":100}'</pre>
    <p class="sub">مع الختم الزمنيّ وقّع <span class="mono ltr">"ts.body"</span> بدل الجسم وحدَه — فالطلبُ الملتقَط لا يُعاد بعد خمسِ دقائق. وهو اختياريٌّ اليوم، والشارةُ على كلِّ نقطةٍ تقول أيُّها تبنّته.</p>
</section>
@endsection
