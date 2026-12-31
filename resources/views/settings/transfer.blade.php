{{-- (WP-9.4 · spec §7.11 · §7.12 · §35) **نقلُ الإعدادات بين التنصيبات.**

     تصديرٌ لا يحمل سرّاً ولا صفَّ حالة، واستيرادٌ **بخطوتين**: قراءةٌ وفرقٌ ووسمُ
     خطرٍ أولاً — بلا كتابةِ حرف — ثم تأكيدٌ يطبّق عبر الكاتب الواحد. وهذا غيرُ
     استعادةِ النسخة الكاملة (‏`php artisan hub:import`) ولا يُخلط بها. --}}
@php
    $frozen = (bool) (collect($runtimeFlags ?? [])->firstWhere('key', 'security.freeze_exports')['on'] ?? false);
    $plan = $importPlan ?? null;
@endphp

<section class="st-pane" id="transfer">
    <header class="st-gh"><h3>نقل الإعدادات بين التنصيبات</h3></header>
    <div class="st-tr">
        <div><h4>التصدير</h4>
            <p>ملفُّ JSON لما ضُبط فعلاً هنا، مختوماً بالنسخة والتاريخ. لا يخرج فيه سرٌّ قطّ.</p>
            @if ($frozen)
                <div class="st-say">⚠️ <b>تجميدُ التصدير مرفوعٌ الآن</b>: كلُّ تصديرٍ مصدودٌ برمز ٤٢٣ حتى للمالك. يُنزَّل من <a href="{{ route('security.index') }}">مركز الأمان</a>.</div>
            @else
                <a class="btn p" href="{{ route('settings.export') }}">⬇️ صدّر الإعدادات (JSON)</a>
            @endif
        </div>
        <i aria-hidden="true">←</i>
        <div><h4>الاستيراد</h4>
            <p>الرفعُ يقرأ ويقارن ولا يكتب: ترى الحالي والقادم لكل مفتاح، ثم تؤكّد بزرٍّ مستقلّ.</p>
            <form method="POST" action="{{ route('settings.import') }}" enctype="multipart/form-data">
                @csrf
                <input class="inp" aria-label="ملف الإعدادات للاستيراد" type="file" name="file" accept=".json,application/json">
                <button class="btn">📤 اقرأ الملف واعرض الفرق</button>
            </form>
            @error('file')<div class="ferr">{{ $message }}</div>@enderror
        </div>
    </div>
    <details class="ax-hid"><summary>ما الذي لا يُنقل؟</summary><p class="sub">الأسرار: مفتاحٌ مشفَّرٌ بمفتاح تطبيقٍ آخر لا يُفَكّ هناك، فيُذكر اسمُه لتضبطه من شاشته. وصفوفُ الحالة التشغيلية (نبضاتُ المجدولات وآخرُ نجاح التكاملات والوضع التجريبي) لأن نقلها يكذب على مراقبة التنصيب الجديد. واستعادةُ نسخةٍ احتياطية كاملة شيءٌ آخر: <span class="mono ltr">php artisan hub:import</span></p></details>

    {{-- ═ الفرقُ والتأكيد — الخطوات ٣ إلى ٦ ═ --}}
    @if ($plan)
        <div class="st-prev">
            <h3>ملفٌّ مقروءٌ ينتظر تأكيدَك @if (! empty($plan['from']['version']))<small>من نسخة <bdi class="mono ltr">{{ $plan['from']['version'] }}</bdi></small>@endif</h3>
            <p>{{ count($plan['ok']) }} سيتغيّر، {{ count($plan['same']) }} بلا تغيير، {{ count($plan['bad']) }} مرفوض.@if (! empty($plan['risky'])) <b>فيه مفتاحٌ عالي الخطورة — يُطلب تأكيدُ هويتك.</b>@endif</p>
            @if ($plan['ok'])
                <ul class="st-diff">
                    @foreach ($plan['ok'] as $row)
                        <li class="{{ $row['risky'] ? 'hot' : '' }}"><b>{{ $row['label'] }}</b><small class="mono ltr">{{ $row['key'] }}</small>
                            <span><del><bdi class="mono ltr">{{ $row['before'] === '' ? '— (على افتراضيّه)' : \Illuminate\Support\Str::limit($row['before'], 60) }}</bdi></del><i aria-label="يصير">←</i><ins><bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($row['after'], 60) }}</bdi></ins></span>
                            @if ($row['risky'])<em title="عالي الخطورة — يُطلب تأكيدُ الهوية قبل التطبيق">⚠️ عالي الخطورة</em>@endif
                            @php $imp = \App\Support\Platform\SettingImpact::of($row['key'], $row['after']); @endphp @if ($imp)<b class="sub">{{ $imp['text'] }}</b>@endif</li>
                    @endforeach
                </ul>
                <form method="POST" action="{{ route('settings.import.apply') }}">
                    @csrf
                    <button class="btn p" data-confirm="تطبيقُ {{ count($plan['ok']) }} مفتاحاً على هذا النظام؟ تسري فوراً، ويُسجَّل كلُّ مفتاحٍ في تاريخ الإعدادات وسجل التدقيق.">✅ أكّد التطبيق</button>
                </form>
            @else
                @include('partials.empty', ['icon' => '📄', 'text' => 'لا مفتاحَ في هذا الملف يغيّر شيئاً على هذا النظام'])
            @endif
            @if ($plan['bad'])
                <h4>ما رُفض ولماذا</h4>
                <ul class="st-own">@foreach ($plan['bad'] as $row)<li><bdi class="mono ltr">{{ $row['key'] }}</bdi><p>{{ $row['why'] }}</p></li>@endforeach</ul>
            @endif
        </div>
    @endif
</section>
