<?php

namespace App\Http\Middleware;

use App\Support\Security\ContentSecurity;
use Closure;
use Illuminate\Http\Request;

/** ترويسات أمنية موحدة لكل الاستجابات */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if (method_exists($response, 'header')) {
            $response->header('X-Frame-Options', 'SAMEORIGIN');
            $response->header('X-Content-Type-Options', 'nosniff');
            $response->header('Referrer-Policy', 'strict-origin-when-cross-origin');
            // الكاميرا والميكروفون محظوران؛ والموقع **مسموحٌ لأصلنا وحده** `(self)`
            // لا مفتوحٌ للجميع ولا محظورٌ كلياً: التقاطُ موقع الحضور والتنفيذ الميدانيّ
            // يحتاجه (بموافقة المتصفح لحظياً)، وكان `geolocation=()` يحجبه بصمتٍ حتى
            // عن صفحاتنا. `(self)` يقصره على مستنداتنا ويمنع أيَّ إطارٍ أجنبيّ من طلبه.
            // والميكروفون (C-027) لأصلنا في الصفحة التي عُرض فيها زرُّ السؤال بالصوت وحدَها، ومغلقٌ في غيرها
            $mic = $request->attributes->get('ask_voice') === true ? '(self)' : '()';
            $response->header('Permissions-Policy', "camera=(), microphone={$mic}, geolocation=(self)");

            // **HSTS — يُثبّت HTTPS ويمنع هبوطَ الاتصال** (v2.357): النظامُ خلف تسجيل
            // دخولٍ وكعكةُ جلسته `secure`، فلا معنى لقبول HTTP. تُرسَل فقط على اتصالٍ
            // آمن (أو خلف بروكسي ينهي TLS) كي لا تُثبَّت على http محليّ؛ والمتصفّح لا
            // يعبأ بها إلا إذا وصلته عبر HTTPS، فإرسالُها بلا ضرر.
            if ($request->isSecure() || strtolower((string) $request->header('X-Forwarded-Proto')) === 'https') {
                $response->header('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
            }

            // **CSP دفاعيّة لا تكسر الواجهة** (v2.357): الواجهةُ تعتمد أنماطاً ونصوصاً
            // مضمّنة، فحصرُ `script-src`/`style-src` يكسرها — لكنّ هذه الثلاثة أمانٌ
            // خالصٌ بلا كسر: تمنع اختطافَ `<base>`، وحقنَ الإضافات (`object`)، وتأطيرَ
            // الموقع من غيره. لا تُكتب إن كان متحكّمٌ قد ضبط سياسةً أخصّ (خدمةُ
            // المرفقات تقفل `default-src 'none'`) كي لا تُضعَّف بالأوسع.
            //
            // **وسياسةُ السكربتات بوضعٍ يختاره المالك** (بند الدَّين #12 · FE-03 ·
            // `security.csp_script`): `enforce` (الافتراضي منذ v2.617) يضمّها إلى السياسة
            // المفروضة؛ `report` يُعلنها في ترويسة Report-Only فيُبلغ المتصفّحُ ولا يحجب؛
            // `off` يُسقطها. على صفحات HTML وحدها — ولا تمسّ سياسةً أخصّ.
            if (! $response->headers->has('Content-Security-Policy')) {
                $csp = "base-uri 'self'; object-src 'none'; frame-ancestors 'self'";
                $mode = self::isHtml($response) ? ContentSecurity::mode() : 'off';
                if ($mode === 'enforce') $csp .= '; ' . ContentSecurity::scriptPolicyWithReport();
                $response->header('Content-Security-Policy', $csp);
                if ($mode === 'report' && ! $response->headers->has('Content-Security-Policy-Report-Only')) {
                    $response->header('Content-Security-Policy-Report-Only', ContentSecurity::scriptPolicyWithReport());
                }
            }

            // **لا يظهر في جوجل**: نظامٌ خاصٌّ خلف تسجيل دخول لا مكان له في فهرس
            // بحثٍ عامّ. الترويسة أقوى من robots.txt وحدها: تُطبَّق على **كل** استجابة
            // (حتى المرفقات وروابط التوقيع المشارَكة خارجاً)، وتقول للزاحف «لا تفهرس
            // ولا تتبع الروابط ولا تحتفظ بنسخة» — فحتى لو زحف رغم المنع، لا يفهرس.
            // تُكتب هنا بعد المتحكّمات فتَغلب أيَّ noindex أضيق كتبه متحكّمٌ سابق.
            $response->header('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');

            // **وسمُ صفحات الجلسة** (v2.323): عاملُ الخدمة كان يخبّئ كلَّ تنقّلٍ
            // ناجح، فصفحةُ مستخدمٍ بمحتواها تُقدَّم بعد خروجه أو لمستخدمٍ آخر على
            // الجهاز نفسه. الوسمُ يُخبره أيَّ استجابةٍ لا يُخبّئ — و`no-store`
            // تمنع خبيئةَ المتصفح والوسطاء عنها كذلك.
            if ($request->user()) {
                $response->header('X-Lyn-Auth', '1');
                $response->header('Cache-Control', 'no-store, private');
            }
        }

        return $response;
    }

    /** صفحةُ HTML (أو بلا نوعٍ معلَن بعد — استجابةُ القالب لا تكتبه قبل الإرسال) */
    protected static function isHtml($response): bool
    {
        $type = (string) $response->headers->get('Content-Type', '');

        return $type === '' || str_contains(strtolower($type), 'text/html');
    }
}
