@extends('layouts.app')
@section('title', 'مركز المراسلة')
@section('content')
<div class="hero">
    <div>
        <h2>📨 مركز المراسلة</h2>
        <div class="sub">
            ثلاثُ قنوات، وما ينتظر في كلٍّ منها، وما وصل، وما فشل
        </div>
    </div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('integrations.index') }}">↪ مركز التكاملات</a>
</div>

{{-- ═ القنوات: كلُّ قناةٍ لوحةٌ يخرج منها خطُّ التسليم بمحطاته ═ --}}
@php
    $lanes = [
        'tg' => ['تلجرام', $tgReady ? 't-ok' : 't-wn', $tgReady ? 'مهيأ' : 'بلا توكن'],
        'mail' => ['البريد الإلكتروني', $mailReal ? 't-ok' : 't-bad', $mailReal ? 'يرسل فعلاً' : 'وضع السجل!'],
        'app' => ['داخل التطبيق', 't-ok', 'أصيل'],
    ];
    if (isset($grid['push'])) $lanes['push'] = ['دفعٌ أُجّل للجوال', 't-g', 'بعد الهدوء'];
    foreach ($grid as $ch => $_) { $lanes[$ch] ??= [$ch, 't-g', 'في الطابور']; }
@endphp
<section class="tc-lanes">
    @foreach ($lanes as $ch => [$ln, $lt, $ls])
        @php $st = $grid[$ch] ?? null; @endphp
        <article class="{{ $lt }}">
            <div class="gate">
                <h3>{{ $ln }}</h3><span class="tc-lamp">{{ $ls }}</span>
                @if ($ch === 'tg')
                    <p>التوكن {{ $tgReady ? 'موجود (مشفَّر)' : 'غائب' }} · القناة الافتراضية <span class="mono ltr">{{ $tgChat ?: '—' }}</span></p>
                    <div class="crow">
                        @if ($tgReady)
                            <form method="POST" action="{{ route('integrations.messaging.test') }}">@csrf
                                <input type="hidden" name="channel" value="tg">
                                <button class="btn p xs">🧪 أرسل تجريبية</button></form>
                        @endif
                        <a class="btn ghost xs" href="#tgcfg">⚙️ ضبط تلجرام</a>
                    </div>
                @elseif ($ch === 'mail')
                    <p>المُرسِل الحالي <span class="mono ltr">{{ $mailer }}</span> · المصدر: {{ $mailFromScreen ? 'حقول النظام أدناه' : 'ملف .env على الخادم' }}</p>
                    @unless ($mailReal)<p class="warn"><b>كلُّ بريدٍ «ينجح» يُكتب في ملف السجل ولا يغادر الخادم</b> — رسائلُ التوقيع والتذكيرات لا تصل أحداً. املأ حقول SMTP أدناه.</p>@endunless
                    <div class="crow">
                        <form method="POST" action="{{ route('integrations.messaging.test') }}">@csrf
                            <input type="hidden" name="channel" value="mail">
                            <button class="btn p xs">🧪 أرسل تجريبية</button></form>
                        <a class="btn ghost xs" href="#mailcfg">⚙️ حقول SMTP</a>
                    </div>
                @elseif ($ch === 'app')
                    <p>إشعارات الجرس أعلى الشاشة — لا تحتاج إعداداً. {{ $prefsUsers }} مستخدمون لهم تفضيلات وجهةٍ خاصة من ملفهم الشخصي.</p>
                @endif
            </div>
            <ol>
                @if ($ch === 'app' && ! $st)
                    <li><b>{{ number_format($inappCount) }}</b>كل الإشعارات</li><li class="t-ok"><b>{{ number_format($inappWeek) }}</b>آخر ٧ أيام</li>
                @elseif ($st)
                    @php $q = $queue[$ch] ?? ['due' => 0, 'held' => 0]; @endphp
                    <li class="{{ $q['due'] ? 't-wn' : '' }}"><b>{{ $q['due'] }}</b>بالانتظار</li>
                    @if ($q['held'])<li><b>{{ $q['held'] }}</b>مؤجَّلة للهدوء</li>@endif
                    <li><b>{{ $st['sending'] ?? 0 }}</b>قيد الإرسال</li>
                    <li class="t-ok"><b>{{ $st['sent'] ?? 0 }}</b>أُرسلت</li>
                    <li class="{{ ($st['failed'] ?? 0) ? 't-bad' : '' }}"><b>{{ $st['failed'] ?? 0 }}</b>فاشلة</li>
                    @if ($st['skipped'] ?? 0)<li><b>{{ $st['skipped'] }}</b>زال سببُها</li>@endif
                @else
                    <li class="nil">لم تُصفَّ رسالة بعد</li>
                @endif
            </ol>
        </article>
    @endforeach
    <footer>
        <span>عامل التسليم يعمل كل ٥ دقائق — آخر نبضة: <b class="mono ltr">{{ $heartbeat ? \Illuminate\Support\Carbon::parse($heartbeat)->diffForHumans() : 'لم يعمل بعد' }}</b></span>
        <form method="POST" action="{{ route('integrations.messaging.retry') }}">@csrf
            <button class="btn ghost xs">♻️ أعد الفاشل وسلّمه الآن</button></form>
    </footer>
</section>

@if ($failed->count())
    <section class="tc-tries">
        <h3>آخر الرسائل الفاشلة <small>الخطأ يقول العلاج</small></h3>
        @foreach ($failed as $f)
            <article class="t-bad"><b>{{ ['tg' => 'تلجرام', 'mail' => 'بريد'][$f->channel] ?? $f->channel }}</b>
                {{-- (WP-2.6) المعاينةُ عبر المقنِّع الواحد: كان النصُّ يُطبع كاملاً
                     ومنه رسائلُ sign_otp — رمزُ توقيعٍ سارٍ معروضاً لكل فاتح شاشة --}}
                <div><p class="ferr" dir="auto">{{ $f->error }}</p><small>{{ $f->kind }} — {{ \App\Support\Ops\Integrations::outboxPreview($f->kind, $f->text) }}</small></div>
                <time>{{ \Illuminate\Support\Carbon::parse($f->created_at)->diffForHumans() }}</time></article>
        @endforeach
    </section>
@endif

@if ($heldBack)
<section class="tc-form" id="held">
    <h3>ينتظر نظرك قبل أن يخرج</h3>
    <p class="sub">وُقف لأن ما يُرسَل أو وجهتَه تغيّر ولم يُسجَّل من غيّره، أو لأن مسارَه حُذف قبل أن يخرج. إن كان كما تريد فأفرج عنه ويخرج ما انتظر، وإلا فأوقف ما يرسله أو صحّحه من شاشته.</p>
    @foreach ($heldBack as $w)
    <form method="POST" action="{{ route('integrations.messaging.release') }}" class="lw-c">
        @csrf
        <input type="hidden" name="kind" value="{{ $w['kind'] }}"><input type="hidden" name="id" value="{{ $w['id'] }}"><input type="hidden" name="seen" value="{{ $w['seen'] }}">
        <b>{{ $w['type'] }}: {{ $w['name'] }}</b>
        @foreach ($w['lines'] as $line)<p dir="auto">{{ $line }}</p>@endforeach
        <p class="sub">{{ $w['waiting'] ? 'ينتظر: ' . \App\Support\Platform\Counted::of($w['waiting'], 'message') : 'لا شيءَ ينتظر الآن، ويقف ما يأتي' }}</p>
        <button class="btn p">أفرج عنه كما هو أعلاه</button>
    </form>
    @endforeach
</section>
@endif

{{-- ═ ضبط تلجرام — في مركز التكامل لا في الإعدادات العامة ═ --}}
<div class="tc-pair">
<section class="tc-form" id="tgcfg">
    <h3>ضبط تلجرام</h3>
    <p class="sub">اترك حقل التوكن فارغاً للإبقاء على المخزون.</p>
    <form method="POST" action="{{ route('integrations.messaging.telegram') }}" >
        @csrf
        <label>توكن بوت تلجرام <span class="sub">(من ‎@BotFather — يُخزَّن مشفَّراً)</span>
            <input class="inp ltr" type="password" name="tg_token" value="" maxlength="200" dir="ltr" placeholder="{{ $tgReady ? '•••••• (محفوظ)' : '123456:ABC-DEF...' }}"></label>
        <label>القناة الافتراضية <span class="sub">(‎@channel أو معرّفٌ رقميّ مثل ‎-100…)</span>
            <input class="inp ltr" name="tg_chat" value="{{ old('tg_chat', $tgChat) }}" maxlength="120" dir="ltr" placeholder="@your_channel"></label>
        <button class="btn p">حفظ ضبط تلجرام</button>
    </form>
    <div class="sub">
        لاستخراج معرّف القناة: أضف البوت لقناتك، أرسل رسالة، ثم افتح
        <span class="mono ltr">api.telegram.org/bot&lt;التوكن&gt;/getUpdates</span> وخذ <span class="mono ltr">chat.id</span>.
    </div>
</section>

{{-- ═ حقول SMTP — داخل النظام لا في ملف الخادم ═ --}}
<section class="tc-form" id="mailcfg">
    <h3>ضبط البريد بالحقول <small>بلا لمس ملف الخادم</small></h3>
    <div class="sub">
        املأ الحقول واحفظ ثم جرّب — تُخزَّن في النظام (كلمةُ المرور مشفَّرة) وتغلب ما في
        <span class="mono ltr">.env</span>. ولإفراغها والعودة للملف: امسح «خادم SMTP» واحفظ من شاشة الإعدادات.
    </div>
    <form method="POST" action="{{ route('integrations.messaging.mail') }}" >
        @csrf
        <label>خادم SMTP<input class="inp ltr" name="host" value="{{ old('host', setting('mail.host', '')) }}" required maxlength="200" dir="ltr" placeholder="smtp.zoho.com"></label>
        <label>المنفذ<input class="inp ltr" type="number" name="port" value="{{ old('port', setting('mail.port', '587')) }}" required min="1" max="65535" dir="ltr"></label>
        <label>التشفير
            <select class="inp" name="encryption">
                @foreach (['tls' => 'TLS (منفذ 587)', 'ssl' => 'SSL (منفذ 465)', 'none' => 'بلا تشفير — لخادم داخلي فقط'] as $ek => $el)
                    <option value="{{ $ek }}" @selected(old('encryption', setting('mail.encryption', 'tls') ?: 'none') === $ek)>{{ $el }}</option>
                @endforeach
            </select>
        </label>
        <label>المستخدم (بريد الدخول)<input class="inp ltr" name="username" value="{{ old('username', setting('mail.username', '')) }}" required maxlength="200" dir="ltr" placeholder="no-reply@yourdomain.com"></label>
        <label>كلمة المرور <span class="sub">(App Password مع التحقق الثنائي — واتركها فارغةً للإبقاء على المخزون)</span>
            <input class="inp ltr" type="password" name="password" value="" maxlength="500" dir="ltr" placeholder="{{ setting('mail.password') ? '••••' : '' }}"></label>
        <label>عنوان المُرسِل<input class="inp ltr" name="from_address" value="{{ old('from_address', setting('mail.from_address', '')) }}" required maxlength="200" dir="ltr" placeholder="no-reply@yourdomain.com"></label>
        <label>اسم المُرسِل<input class="inp" name="from_name" value="{{ old('from_name', setting('mail.from_name', '')) }}" maxlength="120" placeholder="اسم منشأتك"></label>
        <button class="btn p">حفظ ضبط البريد</button>
    </form>
</section>

</div>

{{-- ═ ساعات الهدوء ═ --}}
<section class="tc-form" id="quiet">
    <h3>ساعات الهدوء <small>{{ $quietUntil ? 'نحن فيها حتى ' . $quietUntil->format('H:i') : ($quiet['on'] ? 'مفعّلة' : 'مطفأة') }}</small></h3>
    <p class="sub">ينتظر الدفعُ إلى الجوال وتلجرام والبريد نهايتَها، ثم يُرسل ما بقي سببُه. والجرسُ داخل النظام لا ينتظر، ولا الأعطالُ الحرجة والأمنُ وموافقةٌ تنتهي اليوم، ولا رسائلُ التوقيع ورموزُ الدخول.</p>
    <form method="POST" action="{{ route('integrations.messaging.quiet') }}">
        @csrf
        <label class="chk"><input type="checkbox" name="on" value="1" @checked(old('from') !== null ? old('on') : $quiet['on'])> أوقف ما ليس حرجاً في هذه الساعات</label>
        @foreach (['from' => 'من الساعة', 'to' => 'إلى الساعة'] as $qk => $ql)
            <label>{{ $ql }} <span class="sub">(بتوقيت المنشأة)</span>
                <select class="inp" name="{{ $qk }}" data-cf>
                    @for ($h = 0; $h < 24; $h++)<option value="{{ $h }}" @selected((int) old($qk, $quiet[$qk]) === $h)>{{ sprintf('%02d:00', $h) }}</option>@endfor
                </select>@error($qk)<span class="ferr">{{ $message }}</span>@enderror</label>
        @endforeach
        <button class="btn p">احفظ ساعاتِ الهدوء</button>
    </form>
</section>

{{-- ═ من يكتب ماذا + سلسلة الوجهات ═ --}}
<section class="tc-plain">
    <h3>سلسلة الوجهات <small>أوّلُ محطةٍ فيها وجهةٌ هي التي تُستعمل</small></h3>
    <ol class="tc-way">
        <li><b>الوجهة المكتوبة على الرسالة</b><span>بريد الموقّع مثلاً</span></li>
        <li><b>تفضيل المستخدم المستهدف</b><span>تلجرامه أو بريده البديل من ملفه الشخصي</span></li>
        <li><b>القناة العامة</b><span><span class="mono ltr">notify.tg_chat</span> أو بريد حساب المستخدم</span></li>
    </ol>
    <p class="sub">معرِّفٌ خاطئ في أي محطة = تسريبُ التنبيهات لوجهةٍ غير مقصودة — راجعها دورياً.</p>
</section>
<section class="tc-plain">
    <h3>من يصفّ الرسائل؟</h3>
    <dl class="tc-srcs">
        <div><dt>المسارات الآلية</dt><dd>تلجرام وبريد بحسب فعل المسار</dd></div>
        <div><dt>قواعد التنبيه</dt><dd>داخل التطبيق دائماً، وتلجرام/بريد إن طُلبا في القاعدة</dd></div>
        <div><dt>الملخص اليومي</dt><dd>تلجرام لكل مستخدمٍ فعّله</dd></div>
        <div><dt>التوقيع الإلكتروني</dt><dd>بريد: روابط التوقيع، ورمز التحقق، والنسخ الموقعة، والتذكيرات</dd></div>
    </dl>
</section>

<section class="tc-plain" id="outward">
    <h3>من قرّر ما خرج؟</h3>
    <p class="sub">لكلِّ ما يخرج إلى غير أهل النظام سطرٌ: من قرّره، أو من أين جاء إن لم يُعرف له أحد. ويبقى السجلُّ كلُّه ولا يُحذف منه شيء.</p>
    @if ($outward)
    <dl class="tc-srcs">
        @foreach ($outward as $d)
        <div><dt>{{ $d['act'] }}@if ($d['to']) <span class="ltr">{{ $d['to'] }}</span>@endif</dt><dd>{{ $d['what'] }}. {{ $d['who'] }}، {{ $d['at'] }}</dd></div>
        @endforeach
    </dl>
    @else
    <p class="sub">لم يخرج شيءٌ منذ فُتح هذا السجل.</p>
    @endif
</section>

{{-- ═ الدليل التفصيلي ═ --}}
<section class="tc-manual">
    <h3>دليل الإعداد</h3>

    <details><summary>✈️ تلجرام خطوةً خطوة — من الصفر إلى أول رسالة</summary>
        <div>
            <b>١)</b> افتح محادثةً مع <span class="mono ltr">@BotFather</span> في تلجرام ← <span class="mono ltr">/newbot</span> ← اتبع الأسئلة — يعطيك <b>التوكن</b>.<br>
            <b>٢)</b> ضع التوكن في <a href="#tgcfg">ضبط تلجرام أعلاه</a> ← «توكن بوت تلجرام» — يُخزَّن مشفَّراً.<br>
            <b>٣)</b> <b>معرف القناة/المجموعة:</b> أضف البوت لقناتك أو مجموعتك، أرسل فيها أي رسالة، ثم افتح
            <span class="mono ltr">api.telegram.org/bot&lt;التوكن&gt;/getUpdates</span> في المتصفح — تجد
            <span class="mono ltr">"chat":{"id":-100…}</span>. ضع هذا الرقم في «قناة تلجرام الافتراضية».<br>
            <b>٤)</b> ولوجهةٍ شخصية: كلُّ مستخدمٍ يضع معرفَ محادثته في ملفه الشخصي ← «وجهات التنبيه» فتصله تنبيهاتُه هو لا القناة العامة.<br>
            <b>٥)</b> اضغط <b>🧪 أرسل تجريبية</b> أعلاه — وصولُها يعني اكتمال الطريق.
        </div>
    </details>

    <details><summary>📧 البريد خطوةً خطوة — SMTP في .env</summary>
        <div>
            في ملف <span class="mono ltr">.env</span> على الخادم:<br>
            <span class="mono ltr">MAIL_MAILER=smtp</span><br>
            <span class="mono ltr">MAIL_HOST=smtp.مزوّدك</span> · <span class="mono ltr">MAIL_PORT=587</span> · <span class="mono ltr">MAIL_ENCRYPTION=tls</span><br>
            <span class="mono ltr">MAIL_USERNAME=…</span> · <span class="mono ltr">MAIL_PASSWORD=…</span><br>
            <span class="mono ltr">MAIL_FROM_ADDRESS=no-reply@نطاقك</span> · <span class="mono ltr">MAIL_FROM_NAME="اسم منشأتك"</span><br>
            ثم <span class="mono ltr">php artisan config:clear</span> واضغط <b>🧪 أرسل تجريبية</b>.<br>
            <b>تنبيه:</b> القيمة <span class="mono ltr">log</span> تعني أن البريد يُكتب في ملف السجل «بنجاح» ولا يصل أحداً —
            وهي الافتراضيةُ عند التنصيب، فلا تظنّ البريدَ يعمل قبل التجريبية.<br><br>
            <b>مثال Zoho Mail جاهزاً:</b><br>
            <span class="mono ltr">MAIL_HOST=smtp.zoho.com</span> (أو <span class="mono ltr">smtp.zoho.eu</span> / <span class="mono ltr">smtp.zoho.sa</span> بحسب مركز بيانات حسابك — تعرفه من رابط دخولك) ·
            <span class="mono ltr">MAIL_PORT=587</span> · <span class="mono ltr">MAIL_ENCRYPTION=tls</span><br>
            وثلاثُ عثراتٍ تخصّه: <b>١)</b> مع التحقق الثنائي كلمةُ المرور هي <b>App Password</b> تولَّد من
            Settings ← Security ← App Passwords — كلمةُ الحساب العادية ترجع <span class="mono ltr">535</span>.
            <b>٢)</b> اجعل <span class="mono ltr">MAIL_FROM_ADDRESS</span> هو <span class="mono ltr">MAIL_USERNAME</span> نفسَه —
            Zoho يرفض مُرسِلاً مختلفاً عن الموثَّق.
            <b>٣)</b> سجلا SPF/DKIM يعطيكهما Zoho Admin Console ← Domains — أضفهما عند مسجِّل نطاقك.
        </div>
    </details>

    <details><summary>📧 البريد من وإلى — الاتجاهان بالتفصيل</summary>
        <div>
            <b>⬅ الصادر (النظام يُرسل):</b> رسائلُ التوقيع الإلكتروني ورموزُ التحقق والتذكيرات وتنبيهاتُ
            القواعد والمسارات — كلُّها عبر SMTP المضبوط في <span class="mono ltr">.env</span> (القسم أعلاه).
            المُرسِل يظهر بـ<span class="mono ltr">MAIL_FROM_ADDRESS</span> — اجعله بريداً على نطاقك
            ومعه سجلا <span class="mono ltr">SPF/DKIM</span> عند مزوّدك وإلا سقط في الرسائل المزعجة.<br><br>

            <b>➡ الوارد (النظام يستقبل):</b> النظام <b>لا يسحب صندوقَ بريدٍ بنفسه</b> — بالتصميم:
            كلُّ جلبٍ خارجي يمرّ عبر n8n، فيبقى النظامُ بلا كلمات مرور بريدٍ مخزونة. الوصفةُ الجاهزة:<br>
            <b>١)</b> في n8n: عقدة <span class="mono ltr">Email Trigger (IMAP)</span> على صندوق الدعم
            (مثل <span class="mono ltr">support@نطاقك</span>).<br>
            <b>٢)</b> بعدها عقدة <span class="mono ltr">HTTP Request</span>:
            <span class="mono ltr">POST {{ url('/api/v1/tickets') }}</span>
            بترويسة <span class="mono ltr">Authorization: Bearer &lt;مفتاح API بنطاق tickets:a&gt;</span>
            وترويسة <span class="mono ltr">Idempotency-Key: &#123;&#123;message-id&#125;&#125;</span>
            — فلا تُنشأ التذكرة مرتين مهما أُعيد التشغيل.<br>
            <b>٣)</b> الجسم: <span class="mono ltr">subject</span> ← عنوان التذكرة،
            <span class="mono ltr">body</span> ← الوصف، والقناة «بريد إلكتروني» — فيصير كلُّ بريد دعمٍ
            <b>تذكرةً</b> تدخل دورةَ SLA والتنبيهات تلقائياً.<br>
            <b>٤)</b> والمستنداتُ الواردة (فواتير الموردين والعقود الممسوحة): وجهتُها شاشةُ
            <a href="{{ route('inboxdocs.index') }}">وارد المستندات</a> حيث تُصنَّف لوحدتها الصحيحة.<br><br>

            <b>🔭 التوسع لاحقاً:</b> بالطريق نفسه تُوصل أي صندوق: بريد المبيعات ← عملاء محتملون
            (<span class="mono ltr">POST /api/v1/clients</span>)، بريد التوظيف ← طلبات التوظيف،
            وكلُّ وحدةٍ لها بابُها في <span class="mono ltr">/api/v1/&#123;module&#125;</span> بنفس الصلاحيات والنطاق.
        </div>
    </details>

    <details><summary>♻️ التسليم والإعادة — كيف تعمل الطوابير</summary>
        <div>
            الرسائل تُصفّ في جدول <span class="mono ltr">outbox</span> ويسلّمها أمر
            <span class="mono ltr">hub:outbox</span> المجدولُ كلَّ ٥ دقائق (نبضتُه أعلاه — تأخرها ربع ساعة يعني أن الجدولة واقفة).<br>
            الفاشلة تبقى بحالها وخطئها حتى تُعاد: من زر <b>♻️</b> أعلاه، أو <span class="mono ltr">php artisan hub:outbox --retry</span>.<br>
            رسالةٌ علقت «قيد الإرسال» أكثر من ١٠ دقائق (انقطاعُ تشغيلٍ سابق) تعود للصف تلقائياً — بلا إرسالٍ مزدوج.
        </div>
    </details>

    <details><summary>💬 وقنوات أخرى؟ واتساب وسلاك وديسكورد</summary>
        <div>
            طريقُها <b>الويبهوك</b>: أنشئ اشتراكاً في <a href="{{ route('webhooks.index') }}">مركز Webhooks</a>
            يبثّ الأحداث إلى n8n أو مباشرةً إلى Incoming Webhook عندهم — والتوقيع HMAC موثَّق في
            <a href="{{ route('integrations.guide') }}">دليل الربط</a>.
        </div>
    </details>
</section>
@endsection
