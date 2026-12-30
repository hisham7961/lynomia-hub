@extends('layouts.app')
@section('title', 'تكامل MDM')
@section('content')
{{-- (مسارُ التصحيح §8/§9) تكاملُ MDM (Intune/Jamf) — الوصلةُ تحمل الإعدادَ لا
     السرَّ (السرُّ في VaultSecret مشفَّراً). كلُّ المزوّدات اليومَ **رصدٌ فقط**:
     جسرُ الفرض الحيّ مؤجَّلٌ — لا حجبَ منفذٍ يُزعَم (C15). للمالك وحدَه. --}}
<div class="hero">
    <div>
        <h2>🛡️ تكامل MDM</h2>
        <div class="sub">
            وصلاتُ Intune وJamf: إعدادٌ ومرجعُ سرّ — لا السرُّ نفسُه
        </div>
    </div>
    <div><a class="btn ghost sm" href="{{ route('endpoints.index') }}">→ الأسطول</a></div>
</div>

{{-- شريطُ الصدق — يبقى ما بقي جسرُ الفرض الحيّ مؤجَّلاً (لا فرضَ زائفاً أبداً) --}}
<div class="flash wn">
    ⚠️ <b>رصدٌ فقط — لا حجبَ منفذٍ يُزعَم.</b>
    جسرُ الفرض الحيّ (Microsoft Graph / Jamf API) مؤجَّلٌ صراحةً؛ فحتى مع اعتماداتٍ مكتملةٍ
    ووصلةٍ مُفعَّلة، يبقى الوضعُ الفعليُّ رصداً وإبلاغاً — الوكيلُ يرصد أحداثَ USB، ولا منفذَ يُحجَب.
</div>

@if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
@if (session('err'))<div class="flash bad">{{ session('err') }}</div>@endif
@if ($errors->any())<div class="flash bad">{{ $errors->first() }}</div>@endif

<section class="tc-links">
    <h3>وصلاتُ التكامل</h3>
    @if ($connections->isEmpty())
        <p class="tc-none">لا وصلةَ تكاملٍ بعد — الأسطولُ يعمل بوضع «رصدٌ فقط» الافتراضيّ الصادق.</p>
    @else
        @php $providerLabel = ['intune' => 'Microsoft Intune', 'jamf' => 'Jamf Pro']; @endphp
        @foreach ($connections as $c)
            <article class="{{ $c->enabled ? 't-ok' : 't-g off' }}">
                <div class="from"><b>{{ $providerLabel[$c->provider] ?? $c->provider }}</b><small class="mono ltr">{{ $c->external_tenant ?? '—' }}</small></div>
                <div class="cable"><span>@if ($c->enabled)<span class="bdg ok">مُفعَّلة</span> <span class="bdg wn">رصدٌ فقط</span>@else<span class="bdg g">مطفأة</span>@endif</span></div>
                <div class="to"><b>{{ $c->company?->name_ar ?? 'عامّة (كل الشركات)' }}</b>
                    {{-- حضورٌ لا قيمة: لا يُعرَض السرُّ أبداً --}}
                    <small>{{ $c->secret_id ? 'السرّ في الخزنة' : 'بلا سرّ' }}</small></div>
                <p>آخر صحّة: {{ $c->last_health_status ?? '—' }}@if ($c->last_health_at) ({{ $c->last_health_at->format('m-d H:i') }})@endif · آخر مزامنة: {{ $c->last_sync_status ?? '—' }}@if ($c->last_sync_at) ({{ $c->last_sync_at->format('m-d H:i') }})@endif</p>
                <div class="crow">
                    <form method="post" action="{{ route('endpoints.mdm.toggle', $c->id) }}">@csrf<button class="btn sm">{{ $c->enabled ? 'إطفاء' : 'تفعيل' }}</button></form>
                    <form method="post" action="{{ route('endpoints.mdm.health', $c->id) }}">@csrf<button class="btn sm ghost">فحص صحّة</button></form>
                    <form method="post" action="{{ route('endpoints.mdm.sync', $c->id) }}">@csrf<button class="btn sm ghost">مزامنة</button></form>
                    <form method="post" action="{{ route('endpoints.mdm.delete', $c->id) }}"
                          data-confirm-native="سحبُ وصلةِ {{ $c->provider }}؟">@csrf<button class="btn sm danger">سحب</button></form>
                </div>
            </article>
        @endforeach
    @endif
</section>

<section class="tc-form">
    <h3>وصلةٌ جديدة <small>السرُّ يُخزَّن في الخزنة مشفَّراً وتحمل الوصلةُ مرجعَه — ويتطلب تصعيدَ هوية</small></h3>
    <form method="post" action="{{ route('endpoints.mdm.store') }}">
        @csrf
        <div><label for="md-p">المزوّد</label><select id="md-p" name="provider" class="inp" required>
            <option value="intune">Microsoft Intune</option>
            <option value="jamf">Jamf Pro</option>
        </select></div>
        <div><label for="md-c">الشركة</label><select id="md-c" name="company_id" class="inp">
            <option value="">— عامّة (كل الشركات) —</option>
            @foreach ($companies as $co)<option value="{{ $co->id }}">{{ $co->name_ar }}</option>@endforeach
        </select></div>
        <div><label for="md-t">المستأجر / النسخة (ليس سرّاً)</label><input class="inp" id="md-t" name="external_tenant" dir="ltr"></div>
        <div><label for="md-s">السرّ (يُشفَّر في الخزنة)</label><input class="inp" id="md-s" name="secret" type="password" dir="ltr" autocomplete="new-password"></div>
        <label class="chk"><input type="checkbox" name="enabled" value="1"> تفعيلٌ فوريّ</label>
        <button class="btn p">إنشاء الوصلة</button>
    </form>
</section>
@endsection
