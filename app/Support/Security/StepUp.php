<?php

namespace App\Support\Security;

use App\Models\MobileSession;
use App\Support\Access\OneWrite;
use App\Support\Mobile\MobileSessionService;
use App\Support\Platform\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * تصعيد المصادقة (Step-Up) — إعادةُ تحقّقٍ قبل الأفعال الحسّاسة (المرحلة ج).
 *
 * جلسةٌ مفتوحةٌ لا تكفي لكشف سرٍّ أو تفعيل قفل طوارئ أو تعديل دور: يُعاد
 * التحقّق (رمز TOTP لمن فعّله، وإلا كلمة المرور)، وتُختم النافذةُ في الجلسة
 * لمدةٍ قصيرة قابلة للضبط. فسرقةُ الجلسة وحدها لا تفتح هذه الأبواب.
 *
 * لا نظامَ ثانٍ: يُبنى على TOTP القائم وكلمة المرور القائمة — تصعيدٌ لا بديل.
 */
class StepUp
{
    /** مفتاح ختم النافذة في الجلسة */
    protected const KEY = 'stepup.ok_until';

    /** ما كُتب في النموذج قبل السؤال: `keep` يحفظه و`typed` يعيده */
    private const TYPED = 'stepup.typed';

    /**
     * **فعلُ التدقيقِ لفشلِ التصعيد — صياغةٌ واحدةٌ يملكها هذا الصنف.**
     *
     * كان مكتوباً حرفيّاً في موضعَين: «فشل تصعيد المصادقة» في مسارِ الويب،
     * و«فشلُ تصعيد المصادقة» (بحركةٍ زائدة) في مسارِ الجوال. و`SecurityEvents`
     * يطابق أفعالَ التدقيق بـ`whereIn('audits.action', …)` — **مطابقةٌ نصّيّةٌ
     * تامّة** — وكتالوجُه يحمل الصياغةَ الأولى وحدَها.
     *
     * **فكان فشلُ تصعيدِ المصادقةِ من الجوال لا يُسجَّل حدثاً أمنيّاً
     * إطلاقاً**: لا يظهر في الرادار، ولا تلتقطه قاعدةُ تنبيه، وشدّتُه
     * `warning`. حرفٌ واحدٌ صنع نقطةً عمياء.
     *
     * والصياغةُ المُبقاةُ هي صياغةُ الويب: هي ما في الكتالوج، وما في الاختبارِ
     * القائم، **وما في صفوفِ الإنتاج المكتوبةِ أصلاً** — فتغييرُها يقطع
     * التاريخ، وتغييرُ الأخرى إضافةٌ لا كسر.
     */
    public const AUDIT_FAILURE = 'فشل تصعيد المصادقة';

    /** نافذة الصلاحية بالدقائق — من الإعدادات (افتراضاً ١٠) */
    public static function windowMinutes(): int
    {
        return max(1, (int) setting('security.stepup_minutes', 10));
    }

    /** هل التصعيد ساري المفعول الآن؟ */
    public static function fresh(): bool
    {
        $until = (int) session(self::KEY, 0);

        return $until > 0 && $until >= OneWrite::began()->getTimestamp();
    }

    /**
     * أيؤكّد المعتمِدُ هويّتَه قبل كلِّ كتابةٍ تعتمد سجلاً (`ApprovingWrite`)؟ إعدادٌ مُطفأ.
     * أمّا اعتمادُ الخطة والموازنة والقرار وأوزانه ونسخة الإجراء وشروط الموظف الرقميّ فيطلبه دائماً.
     */
    public static function forApprovals(): bool
    {
        return (string) setting('approval.stepup', '0') === '1';
    }

    /**
     * **السؤالُ من موضع الكتابة**: تمضي إن كان التأكيدُ سارياً، وإلا رمت `IdentityNeeded` بجوابها. ومفتاحُ `/api/v1`
     * والمهمّةُ المجدولة لا إنسانَ خلفهما يجيب، فلا يُسألان.
     *
     * @param  ?array  $keep  ما يعود إلى النموذج بعد التأكيد (null: ما أُرسل كلُّه بلا كلمات المرور)
     */
    public static function demand(string $purpose, ?array $keep = null): void
    {
        $r = request();
        if (auth()->user() === null || $r->attributes->has('api_token')) return;

        if ($r->attributes->has('mobile_session')) $stop = self::phone($r, $purpose);
        elseif ($r->hasSession()) $stop = hub_require_stepup();
        else return;

        if ($stop instanceof RedirectResponse) {
            $stop->setTargetUrl($stop->getTargetUrl() . '&typed=' . self::keep($keep ?? $r->input()));
        }
        if ($stop !== null) throw new IdentityNeeded($stop);
    }

    /**
     * يحفظ ما كُتب في النموذج قبل السؤال ويعيد معرّفَه، يحمله رابطُ التأكيد. ولا تُحفظ كلمةُ مرورٍ ولا ملفّ.
     *
     * @param  array<string, mixed>  $input
     */
    public static function keep(array $input): string
    {
        $secret = ['password', 'password_confirmation', 'current_password', '_token'];
        session([self::TYPED => ['id' => $id = Str::random(16), 'input' => array_diff_key($input, array_flip($secret))]]);

        return $id;
    }

    /**
     * ما كُتب في النموذج قبل هذا السؤال، يُسلَّم مرّةً. في الجلسة نفسِها لا في `withInput`: نبضةُ الإشعارات من صفحة
     * التأكيد تمحو ما يعيش طلباً واحداً. وبمعرّف السؤال، فلا يملأ ما كُتب قبل ساعةٍ نموذجاً عاد إليه من سؤالٍ آخر.
     *
     * @return array<string, mixed>
     */
    public static function typed(string $id): array
    {
        $kept = session(self::TYPED);
        if ($id === '' || ! is_array($kept) || $kept['id'] !== $id) return [];
        session()->forget(self::TYPED);

        return $kept['input'];
    }

    /** تأكيدُ الجوال بغرضٍ مسمّى: null حين توجد مِنحةٌ حيّة للجلسة، وإلا 428 بالغرض والطريقة */
    public static function phone(Request $r, string $purpose): ?JsonResponse
    {
        $session = $r->attributes->get('mobile_session');
        if ($session instanceof MobileSession && MobileSessionService::mobileStepUpFresh($session, $purpose)) return null;

        return Api::error(Api::STEP_UP_REQUIRED, 428,
            'هذا الإجراءُ يتطلّب تأكيدَ الهوية — نفّذ auth/step-up بالغرض المرفق ثم أعد المحاولة',
            ['purpose' => $purpose, 'method' => self::method(auth()->user())]);
    }

    /** يختم نافذةً جديدة بعد نجاح التحقّق */
    public static function stamp(): void
    {
        session([self::KEY => now()->addMinutes(self::windowMinutes())->timestamp]);
    }

    /** يُبطل النافذة (خروج، تغيير كلمة، إلخ) */
    public static function clear(): void
    {
        session()->forget(self::KEY);
    }

    /** طريقةُ التصعيد المطلوبة لهذا المستخدم: totp لمن فعّله وإلا password */
    public static function method($user): string
    {
        return $user && $user->totp_enabled ? 'totp' : 'password';
    }

    /**
     * **فحصُ الاعتماد وحدَه** — دون أيّ حالة (لا `session()`): TOTP لمن فعّله وإلا
     * كلمةُ المرور. استُخرج كي يُعاد استعمالُه من سطحٍ عديمِ الحالة (الجوال · Mobile
     * Readiness · الطور B · Critic F11): الجوالُ يُثبِت المِنحةَ في
     * `mobile_stepup_grants` لا في الجلسة، فيحتاج الفحصَ مجرّداً من الختم.
     */
    public static function checkCredential($user, string $input): bool
    {
        if (! $user) return false;

        return $user->totp_enabled
            ? \App\Support\Security\Totp::verifyOnce((string) $user->totp_secret_cipher, $input, 'stepup:' . $user->id)
            : ($user->password && Hash::check($input, $user->password));
    }

    /** يتحقّق من المُدخَل ويختم النافذة (في الجلسة) عند النجاح — سطحُ الويب */
    public static function verify($user, string $input): bool
    {
        $ok = self::checkCredential($user, $input);
        if ($ok) self::stamp();

        return $ok;
    }
}
