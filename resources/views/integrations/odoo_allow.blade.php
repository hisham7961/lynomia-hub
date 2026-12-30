{{-- الإذنُ بوجهةٍ داخل شبكةٍ خاصة لاتصالٍ واحد: يُعرض ما سيُفتح كما هو، ثم السببُ والشهادةُ إن لزمت --}}
<form method="POST" action="{{ route('integrations.odoo.route', $id) }}" class="od-ask">
    @csrf
    <h4>الإذنُ بوجهةٍ داخل شبكةٍ خاصة</h4>
    <dl>
        <div><dt>الخادم</dt><dd class="mono ltr">{{ $dest }}</dd></div>
        <div><dt>يؤدّي إلى</dt><dd class="mono ltr">{{ implode(', ', $route->addressList()) }}</dd></div>
        <div><dt>لمن</dt><dd>اتصال «{{ $name }}» وحدَه</dd></div>
    </dl>
    <p>لا يفتح هذا الإذنُ غيرَ هذا المضيف والمنفذ والعناوين، ولا يستعمله غيرُ هذا الاتصال. ويسقط إن تبدّل رابطُه، ويُرفض النداءُ إن صار الاسمُ يؤدّي إلى عنوانٍ آخر.</p>
    @if ($route->scheme === 'http')<p class="txt-bad">⚠️ الرابطُ http بلا تشفير: من وصل إلى تلك الشبكة قرأ المفتاحَ على الطريق.</p>@endif
    @error('route')<div class="ferr" role="alert">{{ $message }}</div>@enderror
    <input type="hidden" name="seen" value="{{ \App\Support\Sources\Odoo\PrivateRoute::seen($route) }}">
    <label>السبب<input class="inp" name="reason" id="f-reason" value="{{ old('reason') }}" required maxlength="300" autofocus placeholder="خادمُ أودو على شبكة Tailscale"></label>
    @if ($route->scheme === 'https')
        <label>شهادةٌ خاصة <span class="sub">(اختيارية، حين لا تكون شهادةُ الخادم من جهةٍ معروفة. الصق شهادةَ سلطة الشركة أو شهادةَ هذا الخادم بصيغة PEM، لا مفتاحَها الخاصّ)</span>
            <textarea class="inp ltr mono" name="certificate" id="f-certificate" rows="3" dir="ltr" placeholder="-----BEGIN CERTIFICATE-----"></textarea></label>
    @endif
    <div class="crow"><button class="btn">ائذن بهذه الوجهة</button><a class="btn ghost" href="{{ route('integrations.odoo') }}">إلغاء</a></div>
</form>
