@extends('layouts.app')
@section('title', 'قواعد الحظر والسماح')
@section('content')
{{-- (Work OS · الطور I · WP-I.3 · §39/§42) شاشةُ قواعد IP — للمالك وحدَه (٤٠٤
     لغيره في المتحكّم). كلُّ فعلٍ خلف step-up وقيدِ تدقيقٍ بدلالة
     SECURITY_POLICY_CHANGED، وحمايةُ حبس آخرِ مالكٍ **خادميّة** لا واجهة. --}}
<div class="hero">
    <div>
        <nav class="crumbs" aria-label="مسار التنقل"><span>النظام</span><span aria-hidden="true">‹</span>@include('security.parts.root_crumb')<span aria-hidden="true">‹</span><b>قواعد الحظر والسماح</b></nav>
        <h2>⛔ قواعد الحظر والسماح</h2>
        <div class="sub">دفاعُ IP التكيّفي: حظرٌ وسماحٌ يدويٌّ وآليّ، مؤقتٌ ودائم — allow يفوز block دائماً، والمالكُ المصادَق لا يُحظر أبداً</div>
    </div>
    <a class="btn ghost sm" href="{{ route('security.ips') }}">🌐 ذكاء العناوين</a>
</div>

{{-- بطاقةُ الحالة الصادقة (عائلة C15): التطبيقُ السلطةُ القاطعة ويعمل بلا تبعية؛
     والحافّةُ لا تُدّعى — «غير مُهيّأ» حتى يكتمل اعتمادٌ حقيقيّ (EdgeDefense). --}}
<div class="se-kp">@include('partials.cc.kpis', ['items' => [
    ['label' => 'حظرٌ حيّ', 'value' => $kpi['blocks'], 'tone' => $kpi['blocks'] ? 'wn' : 'ok'],
    ['label' => 'سماحٌ حيّ', 'value' => $kpi['allows']],
    ['label' => 'قواعد آليّة حيّة', 'value' => $kpi['auto'],
     'hint' => 'من سلّم التصعيد الآليّ (١٥ ← ٦٠ ← ١٤٤٠ دقيقة)'],
    ['label' => 'إصابات القواعد', 'value' => $kpi['hits'], 'hint' => 'كم طلباً صُدّ بقواعد الحظر'],
]])</div>

{{-- مساران إلى الداخل: الحافّةُ ثم التطبيق — والحافّةُ لا تُدّعى --}}
<ol class="se-path" aria-label="حالةُ الفرض الصادقة">
    <li class="{{ $edge['edge']['state'] === 'ready' ? 'ok' : 'wn' }}"><b>حظرُ حافّة الشبكة: {{ $edge['edge']['label'] }}</b><span>{{ $edge['edge']['why'] }}</span></li>
    <li class="ok"><b>حظرُ التطبيق: {{ $edge['app']['label'] }}</b><span>{{ $edge['app']['why'] }}</span></li>
</ol>

<form method="POST" action="{{ route('security.blocks.store') }}" class="se-rule">
    @csrf
    <h3>قاعدةٌ جديدة <small>تتطلب تأكيدَ الهوية، ويُرفض خادمياً ما يحبس آخرَ مالك</small></h3>
    <div class="se-mode">
        <label><input type="radio" name="mode" value="block" @checked(old('mode') !== 'allow')><span>⛔ حظر</span></label>
        <label><input type="radio" name="mode" value="allow" @checked(old('mode') === 'allow')><span>✅ سماح <small>يفوز أي حظر</small></span></label>
    </div>
    <label><span>العنوان أو الشبكة (CIDR)</span>
        <input class="inp mono ltr" name="ip" required maxlength="64" placeholder="203.0.113.7 أو 192.168.1.0/24" value="{{ old('ip', $prefill) }}"></label>
    <label><span>المدة بالدقائق (فارغة = دائمة)</span>
        <input class="inp mono ltr" name="minutes" type="number" min="1" max="527040" value="{{ old('minutes') }}"></label>
    <label><span>السبب</span>
        <input class="inp" name="reason" maxlength="400" value="{{ old('reason') }}" placeholder="لماذا؟ — يُختم في التدقيق"></label>
    <button class="btn p" type="submit">حفظ القاعدة</button>
</form>

<div class="se-tools"><h3>القواعد <small>الأحدثُ قراراً أولاً، والمنتهي والملغى أثرٌ لا يُفرَض</small></h3></div>
<ul class="se-rules">
    @forelse ($rows as $rule)
        @php
            $expired = $rule->expires_at !== null && ! $rule->expires_at->isFuture();
            $liveRow = $rule->revoked_at === null && ! $expired;
        @endphp
        <li class="{{ $rule->mode === 'block' ? 'bad' : 'ok' }} {{ $liveRow ? '' : 'off' }}">
            <div class="se-ip"><b>{{ $rule->mode === 'block' ? 'حظر' : 'سماح' }}</b> <bdi class="mono ltr">{{ $rule->ip }}</bdi>@if ($rule->is_cidr)<span>CIDR</span>@endif</div>
            <p><b>{{ $rule->revoked_at !== null ? 'مُلغاة' : ($expired ? 'منتهية' : 'حيّة') }}</b>، {{ $rule->expires_at === null ? 'دائمة' : 'حتى ' . $rule->expires_at->format('Y-m-d H:i') }}، {{ (int) $rule->hits }} إصابة
                <span>{{ $rule->reason ?: 'بلا سببٍ مكتوب' }}</span></p>
            <p class="se-when">{{ $rule->origin === 'auto' ? 'آليّ (درجة ' . $rule->escalation_level . ')' : 'يدويّ' }}<br>{{ $rule->author?->name ?? ($rule->origin === 'auto' ? 'النظام' : '—') }}</p>
            <div class="se-act">
                @if ($liveRow)
                    <form method="POST" action="{{ route('security.blocks.extend', $rule->id) }}">
                        @csrf
                        <input class="inp mono ltr" name="minutes" type="number" min="1" max="527040" value="60" aria-label="دقائق التمديد">
                        <button class="btn ghost xs" type="submit">⏳ تمديد</button>
                    </form>
                    <form method="POST" action="{{ route('security.blocks.revoke', $rule->id) }}"
                          data-confirm="إلغاء قاعدة {{ $rule->ip }}؟ يسري الأثرُ فوراً.">
                        @csrf
                        <button class="btn ghost xs" type="submit">♻️ إلغاء</button>
                    </form>
                @elseif ($rule->revoked_at !== null)
                    <small>أُلغيت {{ $rule->revoked_at->diffForHumans() }}{{ $rule->revoker?->name ? ' — ' . $rule->revoker->name : '' }}</small>
                @endif
            </div>
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا قواعدَ بعد — الدفاعُ التكيّفي جاهزٌ وأولُ قاعدةٍ تسري فوراً'])</li>
    @endforelse
</ul>
{{ $rows->links('partials.pagination') }}
@endsection
