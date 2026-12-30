@extends('layouts.app')
@section('title', $f['title_ar'])
@section('content')
@php
    use App\Support\Platform\FeatureStatus;
    $mob = ['ready' => 'الخلفيّةُ جاهزة', 'development' => 'قيدَ التطوير', 'not_applicable' => 'لا ينطبق'];
    $nat = ['deferred' => 'مؤجَّلة', 'available' => 'متاحة', 'not_applicable' => 'لا ينطبق'];
    $oa  = ['documented' => 'موثَّقة', 'not_applicable' => 'لا ينطبق'];
@endphp

<div class="hero">
    <div>
        <h2>{{ FeatureStatus::icon($f['status']) }} {{ $f['title_ar'] }}</h2>
        <div class="sub">{{ $f['title_en'] }} · <span class="mono">{{ $f['key'] }}</span> · {{ $domain['label_ar'] ?? $f['domain'] }}</div>
    </div>
    <a class="btn ghost sm" href="{{ route('features.index') }}">← السجلّ</a>
</div>

@if (session('ok'))<div class="note ok">{{ session('ok') }}</div>@endif
@if (session('err'))<div class="note wn">{{ session('err') }}</div>@endif

<div class="au-cap">
    <div>
        {{-- الحالةُ والسبب --}}
        <section class="au-now">
            <div class="se-hd">
                <span class="bdg {{ FeatureStatus::tone($f['status']) }}">{{ FeatureStatus::labelAr($f['status']) }} · {{ FeatureStatus::labelEn($f['status']) }}</span>
                @if ($f['available'])<span class="bdg ok">متاحةٌ تشغيليّاً</span>@else<span class="bdg g">غيرُ متاحةٍ بعد</span>@endif
                @if ($f['toggleable_now'])<span class="bdg i">🎚️ قابلٌ للتبديل</span>@endif
                @if ($f['status'] === FeatureStatus::SYSTEM_INVARIANT)<span class="bdg i">🔒 ثابتٌ نظاميّ — لا يُطفأ</span>@endif
            </div>
            @if (($f['reason'] ?? '') !== '')<p><b>لماذا هذه الحالة؟</b> {{ $f['reason'] }}</p>@endif
            @if (($f['desc_ar'] ?? '') !== '')<p>{{ $f['desc_ar'] }}</p>@endif
            @if (($f['limitations'] ?? '') !== '')<div class="note wn"><b>حدود:</b> {{ $f['limitations'] }}</div>@endif
            @if (($f['deferred_notes'] ?? '') !== '')<div class="note">🕒 <b>ملاحظةُ التأجيل:</b> {{ $f['deferred_notes'] }}</div>@endif
        </section>

        {{-- التبديلُ الآمن (للاختياريّة فقط) — عبر Settings::put --}}
        @if ($f['toggleable_now'])
            <section class="se-sec">
                <header><h3>التبديل <small>إطفاؤها يجعل مسارَها يفشل بأمان، ويُكتب في التاريخ والتدقيق</small></h3></header>
                <form method="POST" action="{{ route('features.toggle', $f['key']) }}" class="au-tg"
                      data-confirm="{{ $f['available'] ? 'إطفاءُ' : 'تفعيلُ' }} «{{ $f['title_ar'] }}»؟">
                    @csrf
                    <input type="hidden" name="on" value="{{ $f['available'] ? '0' : '1' }}">
                    <div>
                        <label class="lbl" for="freason">السبب (اختياريّ — يُحفظ في التدقيق)</label>
                        <input class="inp" id="freason" name="reason" maxlength="300" placeholder="لماذا هذا التغيير؟">
                    </div>
                    <button class="btn {{ $f['available'] ? '' : 'p' }} sm" type="submit">{{ $f['available'] ? '⬛ إطفاء' : '✅ تفعيل' }}</button>
                </form>
            </section>
        @endif

        {{-- الشركات: مغلقةٌ حتى يفتحها المالكُ لكلٍّ منها --}}
        @if ($f['per_company'])
            <section class="se-sec" id="companies">
                <header><h3>الشركات <small>مغلقةٌ في كلّ شركةٍ حتى تفتحها لها. والإيقافُ يحجب الأرقام ولا يحذف شيئاً.</small></h3></header>
                @if ($errors->any())<div class="note wn" role="alert">{{ $errors->first() }}</div>@endif
                @if (! $f['available'])<div class="note wn">القدرةُ نفسُها غيرُ متاحةٍ الآن، فلا تعمل في أيّ شركة ولو كانت مفعَّلةً لها.</div>@endif
                @if (! $companies)
                    <p class="sub">لا شركات بعد. <a href="{{ route('m.create', 'companies') }}">أضف شركة</a></p>
                @else
                    <div class="tblwrap"><table class="tbl">
                        <thead><tr><th scope="col">الشركة</th><th scope="col">الحالة</th><th scope="col">آخرُ قرار</th></tr></thead>
                        <tbody>
                        @foreach ($companies as $co)
                            <tr>
                                <td>{{ $co['name'] }}</td>
                                <td><span class="bdg {{ $co['enabled'] ? 'ok' : 'g' }}">{{ $co['enabled'] ? 'مفعَّلة' : 'مغلقة' }}</span></td>
                                <td>@if ($co['at']){{ $co['reason'] }}<br><small class="sub">{{ $co['by'] ?? 'مستخدمٌ محذوف' }}، <span class="mono">{{ $co['at']->format('Y-m-d H:i') }}</span></small>@else<span class="sub">لم يُتَّخذ قرار</span>@endif</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                    <form method="POST" action="{{ route('features.company', $f['key']) }}" class="au-tg">
                        @csrf
                        <div>
                            <label class="lbl" for="fco">الشركة</label>
                            <select class="inp" id="fco" name="company_id" required>
                                @foreach ($companies as $co)<option value="{{ $co['id'] }}" @selected(old('company_id') === $co['id'])>{{ $co['name'] }} ({{ $co['enabled'] ? 'مفعَّلة' : 'مغلقة' }})</option>@endforeach
                            </select>
                        </div>
                        <div>
                            <label class="lbl" for="fcoreason">سببُ القرار</label>
                            <input class="inp" id="fcoreason" name="reason" maxlength="300" required value="{{ old('reason') }}">
                        </div>
                        <button class="btn p sm" type="submit" name="on" value="1">فعّل للشركة</button>
                        <button class="btn sm" type="submit" name="on" value="0">أوقف للشركة</button>
                    </form>
                @endif
            </section>
        @endif

        {{-- الاعتماديّاتُ والحواجز --}}
        @if ($f['depends'] || $f['optional_depends'] || $blockers['blocking'] || $blockers['external'])
            <section class="se-sec"><header><h3>الاعتماديّات</h3></header>
                {{-- ما تتكئ عليه ← هي ← ما يتكئ عليها --}}
                <div class="au-deps">
                    <ul>
                        @foreach ($blockers['blocking'] as $b)<li class="wn"><a href="{{ route('features.show', $b['key']) }}">{{ $b['title'] }}</a><small>حاجزٌ إلزاميّ: {{ FeatureStatus::labelAr($b['status']) }}</small></li>@endforeach
                        @foreach ($f['depends'] as $dep)<li><a href="{{ route('features.show', $dep) }}">{{ \App\Support\Platform\FeatureRegistry::title($dep) }}</a><small>يتوقّف عليها</small></li>@endforeach
                        @foreach ($f['external_depends'] ?: [] as $x)<li class="ext">{{ $x }}<small>نظامٌ خارجيّ مطلوب</small></li>@endforeach
                        @if (($f['provider'] ?? '') !== '')<li class="ext">{{ $f['provider'] }}<small>المزوّد</small></li>@endif
                    </ul>
                    <b>{{ $f['title_ar'] }}</b>
                    <ul>@forelse ($dependents ?: [] as $d)<li><a href="{{ route('features.show', $d['key']) }}">{{ $d['title'] }}</a><small>تعتمد عليها</small></li>@empty<li class="none">لا قدرةَ تعتمد عليها</li>@endforelse</ul>
                </div></section>
        @endif

        {{-- التاريخُ (للقابلِ للتبديل) — من سكّةِ الإعدادات نفسِها --}}
        @if ($f['toggleable_now'])
            <section class="se-sec"><header><h3>آخرُ تغيير</h3></header>
                @if ($history)
                    <div class="sub">{{ $history['at'] }} · بواسطة {{ $history['user'] ?? 'النظام' }} @if(($history['source'] ?? '') !== '')· من {{ $history['source'] }}@endif</div>
                @else
                    <div class="sub">لم تُبدَّل بعد — على افتراضيّها (مُفعَّلة).</div>
                @endif
            </section>
        @endif
    </div>

    {{-- لوحُ الحقائق --}}
    <aside class="au-spec">
        <h3>الحقائق</h3>
        @php
            $fact = function ($label, $value) {
                if ($value === null || $value === '' || $value === []) return;
                echo '<div><span>' . e($label) . '</span><b>' . $value . '</b></div>';
            };
        @endphp
        {!! $fact('من يُدير', $f['permissions'] ? 'صلاحيّة: ' . e(implode('، ', $f['permissions'])) : 'المالك (مركز القدرات)') !!}
        {!! $fact('من يستعمل', e(implode('، ', array_map(fn ($a) => $a === 'client' ? 'العميل' : 'الداخليّ', $f['account_types'])))) !!}
        {!! $fact('أين', $f['admin_surface'] ? '<span class="mono">' . e($f['admin_surface']) . '</span>' : ($f['web_routes'] ? '<span class="mono">' . e(implode(' · ', $f['web_routes'])) . '</span>' : 'داخليّ')) !!}
        {!! $fact('واجهات API', $f['api_routes'] ? '<span class="mono">' . e(implode(' · ', $f['api_routes'])) . '</span>' : ($f['openapi'] === 'documented' ? 'موثَّقة' : 'لا ينطبق')) !!}
        {!! $fact('خلفيّة الجوال', e($mob[$f['mobile_backend']] ?? $f['mobile_backend'])) !!}
        {!! $fact('الجوال الأصيل', e($nat[$f['native_mobile']] ?? $f['native_mobile'])) !!}
        {!! $fact('OpenAPI', e($oa[$f['openapi']] ?? $f['openapi'])) !!}
        {!! $fact('النسخة', $f['introduced'] ? e($f['introduced']) : null) !!}
        {!! $fact('التوثيق', $f['docs'] ? '<span class="mono">' . e($f['docs']) . '</span>' : null) !!}
    </aside>
</div>
@endsection
