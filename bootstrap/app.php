<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
        // أنماطُ الصفحة: عائلتُها وحدها لا الملفُّ الجامع
        $middleware->append(\App\Http\Middleware\PageStyles::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\HubMaintenance::class);
        // فرضُ الدفاع التكيّفي (Work OS · الطور I · WP-I.3): يقرأ مخزنَ ip_rules من
        // خبيئةٍ قصيرة ويصدّ المحظورَ بردٍّ مفاوَضِ النوع — fail-open بالبناء (عطلُ
        // الدفاع لا يصير عطلَ موقع)، والمالكُ المصادَقُ لا يُحظر أبداً وضربتُه تشفي.
        $middleware->appendToGroup('web', \App\Http\Middleware\IpDefense::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\SessionSentry::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\WorkHours::class);
        // مصادقةٌ تكيفية: تفرض 2FA على الأدوار الحسّاسة إن فُعّلت السياسة (مطفأة افتراضاً)
        $middleware->appendToGroup('web', \App\Http\Middleware\Require2faForPrivileged::class);
        // كلمةُ المرورِ المؤقّتة مُلزِمة (محاكاة الجولة 2 · G16): الحسابُ الموسومُ
        // `must_change_password` ولم يُختم تجديدُه بعدُ يُردّ إلى ملفّه ليبدّلها قبل
        // أيِّ عملٍ آخر. علمٌ صريحٌ لا تخمين — فلا يمسّ حساباً قائماً ولا مساراتِ الدخول.
        $middleware->appendToGroup('web', \App\Http\Middleware\ForcePasswordChange::class);
        // حارسُ البوابة (Work OS · SF-5): يُلحَق بعد المصادَقة (StartSession جهّز
        // الجلسة، وauth الروتيّ يردّ الضيف) فيقرأ حسابَ المستخدم؛ حسابُ العميل
        // (account_type=client) لا يبلغ إلا قائمةً بيضاءَ محدودة، وكلُّ ما عداه ٤٠٤
        // فوق مصفوفة الأدوار. الداخليّ لا يمسّه — فلا انحدارَ على شاشةٍ داخلية.
        $middleware->appendToGroup('web', \App\Http\Middleware\PortalGuard::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\AsksForOneCompany::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\TrackVisits::class);
        // الملفُّ المقطَّع يصير ملفاً مرفوعاً عادياً قبل أن يصل المتحكّم
        $middleware->appendToGroup('web', \App\Http\Middleware\ResolveChunkedUploads::class);
        // ختمُ بدء البثّ للتنزيلات — تُخفي به الصفحةُ لوحةَ «يُحضَّر»
        $middleware->appendToGroup('web', \App\Http\Middleware\DownloadPing::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\SecurityHeaders::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\Observability::class);
        // رادارُ الكشف: يُلحَق أخيراً (الأقربَ للمتحكّم) فيلتقط منعَ ٤٠٣ الذي يرميه
        // `abort` من المتحكّم قبل أن يصعد، ويُعيد رميَه فلا يتغيّر ردُّ المنع.
        $middleware->appendToGroup('web', \App\Http\Middleware\AccessRadar::class);
        // وضعُ الصيانة يسري على API كما على الويب (v2.324): كانت الكتابةُ تستمرّ
        // من الباب الخلفيّ أثناء الترحيل — والصيانةُ تُعلَن لتتوقّف الكتابةُ كلُّها
        $middleware->appendToGroup('api', \App\Http\Middleware\HubMaintenance::class);
        // الدفاعُ التكيّفي على API كذلك (WP-I.3): «الحظرُ يعمل في كل مكان» (§42) —
        // الردُّ غلافُ JSON الموحَّد؛ وهويةُ حامل الرمز تُستطلَع عند مطابقة حظرٍ
        // فقط (المالكُ المصادَق بمفتاحه لا يُحظر — نظيرُ استثناء الويب).
        $middleware->appendToGroup('api', \App\Http\Middleware\IpDefense::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\SecurityHeaders::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\Observability::class);
        // رادارُ الكشف على API أيضاً (v2.367): كان مقصوراً على الويب فمُنِعُ ٤٠٣
        // على مسارات API (نطاقٌ ممنوع، سجلٌّ خارج الملكية) لا يُرصد إطلاقاً.
        $middleware->appendToGroup('api', \App\Http\Middleware\AccessRadar::class);
        // وسيطُ توقيع النقاط الطرفية (Work OS · الطور J · WP-J.1): يفرض عقدَ
        // ES256 (docblock ‏App\Support\Security\Es256) — طابعٌ ±300ث + nonce فريد + تحقّقٌ
        // بالمفتاح العامّ المخزَّن — على مجموعة مسارات الأجهزة التي يصلها WP-J.2
        // (heartbeat/أحداث/أوامر). اسمٌ مستعارٌ تلتقطه المجموعة لا إلحاقٌ عامّ.
        // بوّابةُ جلسة الجوال (Mobile Readiness · الطور B · SF-2): تُطابِق ترتيبَ
        // حراس `ApiAuth` وتصادِق رمزَ الوصول في `mobile_sessions` — تلتقطها مجموعةُ
        // `api/mobile/v1` المُصادَقة (لا إلحاقٌ عامّ). المسارُ العامُّ (دخول/تحديث/
        // إعدادات) لا يحملها — التدويرُ يصادِق بـrefresh في معالجه الخاصّ (F5).
        // كلا الاسمين في نداءٍ واحد: `alias()` يستبدل الخريطة كاملةً لا يدمج.
        // سياقُ عرضِ الجوال (Mobile Readiness · الطور C · SF-4): يُلحَق **بعد**
        // `mobile.session` على المجموعة المُصادَقة — يقرأ X-Lynomia-Company/-Client
        // ويتحقّقهما مقابل مجموعةِ المستخدم المسموحة (تضييقُ عرضٍ لا تخويل، لا يوسّع
        // أبداً). اسمٌ مستعارٌ تلتقطه المجموعة لا إلحاقٌ عامّ.
        $middleware->alias([
            'endpoint.signature' => \App\Http\Middleware\EndpointSignature::class,
            'mobile.session'     => \App\Http\Middleware\MobileSessionAuth::class,
            'mobile.context'     => \App\Http\Middleware\MobileContext::class,
            'by.link'            => \App\Http\Middleware\ActsByLink::class,
            'one.company'        => \App\Http\Middleware\AsksForOneCompany::class,
            // سياجُ حساب العميل على سطح الجوال (نظيرُ PortalGuard الويبيّ) — بعد
            // الجلسة (يحتاج الهويّةَ) وقبل المتحكّمات: قائمةٌ بيضاءُ فوق المصفوفة
            'mobile.portal'      => \App\Http\Middleware\MobilePortalGuard::class,
            // فحصُ الملفات المرفوعة: آخرَ كلِّ مجموعةٍ مصادَقة، فلا يشغل غريبٌ الفاحصَ
            'files.scan'         => \App\Http\Middleware\ScanUploads::class,
        ]);
        // الويبهوك الوارد سطحٌ آليّ لا نموذج له: يُصادَق بالرمز في الرابط + توقيع
        // HMAC، فلا CSRF عليه (المُرسِل خدمةٌ خارجية لا متصفّح يحمل الرمز).
        // وتقاريرُ CSP يرسلها المتصفّحُ آلياً بلا رمز (بند الدَّين #12) — متحكّمُها لا يكتب إلا بلاغاً محدوداً.
        $middleware->validateCsrfTokens(except: ['hook/*', 'csp-report']);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // كل استثناء يُجمَّع في مركز الأخطاء (بلا كسر المعالجة الأصلية)
        $exceptions->report(fn (\Throwable $e) => \App\Support\Ops\ErrorLog::exception($e));
        // عقدُ API الواحد: كل استثناءٍ على /api/* يُصيَّر بالغلاف الموحَّد (كود آليّ +
        // request_id + لا تسريبَ أسماء أصنافٍ داخلية) — وغيرُ API يمضي كما كان.
        $exceptions->render(fn (\Throwable $e, \Illuminate\Http\Request $r) => \App\Support\Platform\Api::render($e, $r));
    })->create();
