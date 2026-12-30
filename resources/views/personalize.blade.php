@extends('layouts.app')
@section('title', 'التخصيص')
@section('content')
<div class="hero">
    <div>
        <h2>🎛️ التخصيص</h2>
        <div class="sub">
            يخصك وحدك ولا يغيّر شيئاً لزملائك. <b>الإخفاء تنظيمٌ للعرض لا صلاحية</b>: ما تخفيه يبقى متاحاً بالرابط المباشر والبحث.
        </div>
    </div>
    <form method="POST" action="{{ route('prefs.reset') }}" data-confirm="مسح كل تخصيصك والعودة للافتراضي؟">
        @csrf<button class="btn ghost sm">↺ الضبط الافتراضي</button>
    </form>
</div>

@php
    $hidden = (array) hub_pref('nav.hidden', []);
    $hiddenTop = (array) hub_pref('nav.hidden_top', []);
    $names = (array) hub_pref('nav.names', []);
    $order = (array) hub_pref('nav.order', []);
    $dashHidden = (array) hub_pref('dash.hidden', []);
    $home = (string) hub_pref('home', '');
@endphp

<form method="POST" action="{{ route('prefs.update') }}" class="pf-ps">
    @csrf

    <section class="pf-home"><h3>شاشة البداية <small>أين تهبط بعد تسجيل الدخول؟</small></h3>
        <label class="vh" for="pf-home">شاشة البداية</label>
        <select class="inp" id="pf-home" name="home">
            <option value="dashboard" @selected($home === '' || $home === 'dashboard')>🏠 لوحة التحكم (الافتراضي)</option>
            <optgroup label="الصفحات">
                @foreach ($top as $l)
                    <option value="{{ $l['key'] }}" @selected($home === $l['key'])>{{ $l['label'] }}</option>
                @endforeach
            </optgroup>
            <optgroup label="الوحدات">
                @foreach ($groups as $g)
                    @foreach ($g['items'] as $it)
                        <option value="m:{{ $it['key'] }}" @selected($home === 'm:' . $it['key'])>{{ $g['icon'] }} {{ $it['label'] }}</option>
                    @endforeach
                @endforeach
            </optgroup>
        </select>
    </section>

    {{-- نمط القائمة الجانبية: مساحات عمل مختصرة أو القائمة الكاملة (CTO م2) --}}
    @php $navStyle = hub_pref('nav.style', 'spaces'); @endphp
    <section><h3>نمط القائمة الجانبية <small>لا يمسّ صلاحياتك، وكل رابط يبقى يعمل</small></h3>
        <div class="pf-nav">
            <label><input type="radio" name="nav_style" value="spaces" @checked($navStyle !== 'classic')>
                <span><i aria-hidden="true"><s></s><s></s><s></s><s></s></i><b>مساحات العمل</b><small>قائمة مختصرة بالمجالات، ولكل مجالٍ صفحتُه المركزية</small></span></label>
            <label><input type="radio" name="nav_style" value="classic" @checked($navStyle === 'classic')>
                <span><i class="cl" aria-hidden="true"><s></s><s></s><s></s><s></s><s></s><s></s><s></s><s></s></i><b>القائمة الكاملة</b><small>كل الوحدات مجموعةً في القائمة كما اعتدت</small></span></label>
        </div></section>

    <section><h3>روابط القائمة العلوية <small>اضغط الرابط لتخفيه من قائمتك</small></h3>
        <div class="pf-ch">
            @foreach ($top as $l)<label><input type="checkbox" name="hidden_top[]" value="{{ $l['key'] }}" aria-label="إخفاء {{ $l['label'] }}" @checked(in_array($l['key'], $hiddenTop, true))><span>{{ $l['label'] }}</span></label>@endforeach
        </div></section>

    <section><h3>بطاقات لوحة التحكم <small>اضغط البطاقة لتخفيها، وتعود متى شئت</small></h3>
        <div class="pf-ch board">
            @foreach ($cards as $ck => $cl)<label><input type="checkbox" name="dash_hidden[]" value="{{ $ck }}" aria-label="إخفاء {{ $cl }}" @checked(in_array($ck, $dashHidden, true))><span>{{ $cl }}</span></label>@endforeach
        </div></section>

    <section><h3>كتم الإشعارات <small>ما تكتمه لا يصلك أصلاً. الموافقات والإسناد والرسائل تبقى دائماً</small></h3>
        @php $muted = (array) hub_pref('mute', []); @endphp
        <div class="pf-ch bell">
            @foreach (\App\Models\HubNotification::MUTEABLE as $mk => $ml)<label><input type="checkbox" name="mute[]" value="{{ $mk }}" aria-label="كتم {{ $ml }}" @checked(in_array($mk, $muted, true))><span>{{ $ml }}</span></label>@endforeach
        </div></section>

    @php $chan = \App\Support\Collaboration\NotificationChannels::sheet(auth()->user()); $shut = collect($chan['channels'])->whereNotNull('closed'); @endphp
    <section id="channels"><h3>أين يصلك كلُّ نوع <small>الجرسُ داخل النظام يصله كلُّ ما لم تكتمه. والأعطالُ والتنبيهاتُ الحرجة والأمنُ وموافقةٌ تنتهي اليوم تصل جوالك أيّاً كان اختيارُك هنا</small></h3>
        <table class="pf-ct">
            <thead><tr><th scope="col">النوع</th>@foreach ($chan['channels'] as $c)<th scope="col">{{ $c['label'] }}</th>@endforeach</tr></thead>
            <tbody>
                @foreach ($chan['types'] as $t)
                    <tr><th scope="row">{{ $t['label'] }}<input type="hidden" name="channels[{{ $t['key'] }}][]" value=""></th>
                        @foreach ($chan['channels'] as $c)
                            <td><label><input type="checkbox" name="channels[{{ $t['key'] }}][]" value="{{ $c['key'] }}" aria-label="{{ $t['label'] }}: {{ $c['label'] }}"
                                @checked(in_array($c['key'], $t['on'], true)) @disabled(in_array($c['key'], $t['locked'], true) || ($c['closed'] && $c['key'] !== 'push'))></label></td>
                        @endforeach</tr>
                @endforeach
            </tbody>
        </table>
        @foreach ($shut as $c)<p class="pf-cn"><b>{{ $c['label'] }}:</b> {{ $c['closed'] }}</p>@endforeach
        @if ($chan['quiet']['on'])<p class="pf-cn">ساعاتُ الهدوء من {{ sprintf('%02d:00', $chan['quiet']['from']) }} إلى {{ sprintf('%02d:00', $chan['quiet']['to']) }}: ما ليس حرجاً ينتظر نهايتَها.</p>@endif
    </section>

    <section class="pf-gr"><h3>مجموعات الوحدات <small>رتّبها بالأرقام (الأصغر أولاً)، وأخفِ ما لا يلزمك، وسمِّ الوحدات بلغتك: «العملاء» تصير «الزبائن»</small></h3>
        @foreach ($groups as $gi => $g)
            <details {{ $gi === 0 ? 'open' : '' }}>
                <summary><i aria-hidden="true">{{ $g['icon'] }}</i><b>{{ $g['g'] }}</b><small>{{ count($g['items']) }} وحدة</small></summary>
                <label class="pf-ord" for="ord-{{ $gi }}">ترتيب المجموعة
                    <input class="inp ltr" id="ord-{{ $gi }}" type="number" name="order[{{ $g['g'] }}]" min="0" max="99"
                           value="{{ ($oi = array_search($g['g'], $order, true)) === false ? '' : $oi }}" placeholder="—"></label>
                <ul>
                    @foreach ($g['items'] as $it)
                        <li><label class="pf-hide"><input type="checkbox" name="hidden[]" value="{{ $it['key'] }}" aria-label="إخفاء {{ $it['label'] }}" @checked(in_array($it['key'], $hidden, true))><span>{{ $it['label'] }}</span></label>
                            <label class="vh" for="nm-{{ $it['key'] }}">تسمية بديلة لـ{{ $it['label'] }}</label>
                            <input class="inp" id="nm-{{ $it['key'] }}" name="names[{{ $it['key'] }}]" maxlength="40"
                                   value="{{ $names[$it['key']] ?? '' }}" placeholder="تسمية بديلة"></li>
                    @endforeach
                </ul>
            </details>
        @endforeach</section>

    <div class="formfoot"><button class="btn p">حفظ التخصيص</button></div>
</form>
@endsection
