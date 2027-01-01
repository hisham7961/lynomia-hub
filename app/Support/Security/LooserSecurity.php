<?php

namespace App\Support\Security;

use App\Support\Access\RecordReads;

/**
 * **أيُّ إعدادٍ يُضعف حمايةَ الحسابات والشبكة إن صارت قيمتُه كذا؟** ما أُطفئ من حراستها، وما فُتح من أبوابها. ومن
 * يُضعفها يؤكّد هويّتَه في كلِّ بابٍ يكتب الإعدادات (`LooserApproval`)، ومن يشدّدها لا يُسأل.
 *
 * وإذنُ وجهةٍ خاصةٍ لاتصال أودو واحد له بابُه ويسأل وحدَه (`OdooAccessController::allow`).
 */
final class LooserSecurity
{
    /** حراسةٌ تعمل بـ«١» وحدَها: كلُّ ما سواها إطفاء */
    private const GUARDS = ['security.recovery_two', 'auth.2fa_required_priv', 'security.api_require_2fa', 'security.stepup_secrets',
        'security.inbound_require_timestamp', 'security.autoblock_enabled', 'sec.hours_on', 'sec.strict_files', 'auth.pw_hibp', 'files.sealed', 'backup.encrypt',
        'ask.guard', 'security.lockdown', 'security.freeze_exports', 'security.freeze_tokens'];

    /** ومثلُها ما يعمل بلا أن يُكتب */
    private const GUARDS_FROM_THE_START = ['security.stepup_ops', 'security.stepup_credentials'];

    /** من يشهد لصاحب الحساب عند الدخول الخارجي: تبديلُه وهو يعمل يُدخل من يشهد له غيرُه */
    private const WITNESS = ['auth.oidc_issuer', 'auth.oidc_client_id'];

    /** تصل إليه الملفاتُ ليفحصها، والبريدُ وفيه روابطُ استعادة الكلمة: تبديلُه بعد ضبطه، أو إفراغُه، يُسلّمها إلى غيره */
    private const PASSES_THROUGH = ['files.scanner', 'mail.host'];

    /** بابُ دخولٍ آخر: فتحُه بعد إغلاقه */
    private const DOORS = ['auth.oidc_on', 'auth.pw_reset_on'];

    /** كلّما علا الرقمُ ضعُفت: محاولاتٌ قبل القفل، ومهلُ الروابط والرموز والجلسات. والصفرُ حيث كُتب بلا حدّ */
    private const HIGHER = ['auth.max_fail' => 1, 'security.autoblock_threshold' => 2, 'sec.strict_minutes' => 1, 'portal.activation_ttl_min' => 5, 'endpoint.enroll_ttl_min' => 5,
        'mobile.access_ttl_min' => 1, 'mobile.refresh_ttl_days' => 1, 'mobile.mfa_challenge_min' => 1, 'security.alert_cooldown_min' => 1,
        'security.export_stepup_rows' => null, 'api.token_max_days' => null];

    /** وكلّما نزل: طولُ الكلمة، ومدّةُ القفل، وكم يبقى أثرُ من دخل ومن قرأ. والقيمةُ أدنى ما تقبله الشيفرة */
    private const LOWER = ['auth.pw_min' => 0, 'auth.pw_history' => 0, 'auth.lock_min' => 1, 'esign.pass_min' => 4, 'security.autoblock_window_min' => 1,
        'security.sessions_keep_days' => 30, 'security.ip_keep_days' => 30, 'retention.record_reads_days' => 30, 'retention.visits_days' => 30];

    /** ما لا يذكر سجلُّ الإعدادات افتراضيَّه */
    private const UNLESS_WRITTEN = ['mobile.access_ttl_min' => 15, 'mobile.refresh_ttl_days' => 30, 'mobile.mfa_challenge_min' => 5, 'security.alert_cooldown_min' => 60,
        'retention.record_reads_days' => 365, 'retention.visits_days' => 90];

    private const CSP = ['off' => 0, 'report' => 1, 'enforce' => 2];

    /** @param string $was النافذةُ الآن، و`$now` المقصودة: والفارغةُ منهما صارت افتراضيَّها قبل أن تصل */
    public static function by(string $key, string $was, string $now): bool
    {
        [$was, $now] = array_map(fn (string $v) => $v === '' ? (string) (self::UNLESS_WRITTEN[$key] ?? '') : $v, [$was, $now]);

        return match (true) {
            in_array($key, self::GUARDS, true) => $was === '1' && $now !== '1',
            in_array($key, self::GUARDS_FROM_THE_START, true) => in_array($was, ['', '1'], true) && $now !== '1',
            in_array($key, self::DOORS, true) => $was !== '1' && $now === '1',
            in_array($key, self::PASSES_THROUGH, true) => $was !== '' && $now !== $was,
            array_key_exists($key, self::HIGHER) => self::upTo($now, self::HIGHER[$key]) > self::upTo($was, self::HIGHER[$key]),
            // ما لم يُسجَّل بعدُ لا يُقصَّر
            $key === 'retention.record_reads_days' && RecordReads::modules() === [] => false,
            array_key_exists($key, self::LOWER) => max(self::LOWER[$key], (int) $now) < max(self::LOWER[$key], (int) $was),
            // صفرٌ: مدّةُ الخادم (`SESSION_LIFETIME`)، ولا تُعرف إلا وهي السارية
            $key === 'auth.session_min' => (int) $now !== (int) $was && ((int) $now === 0 || (int) $now > ((int) $was ?: (int) config('session.lifetime'))),
            // وحدةٌ كان يُسجَّل من يقرؤها ولم يعد
            $key === 'audit.read_modules' => array_diff(self::watched($was), self::watched($now)) !== [],
            // الوضعُ الصارم من هذه الساعة إلى بداية الدوام: تأخيرُ أوّله أو تقديمُ آخره يقصّره
            $key === 'sec.strict_from' => $now > $was,
            $key === 'sec.hours_start' => $now < $was,
            $key === 'security.autoblock_steps' => self::shorter(self::minutes($now), self::minutes($was)),
            // ما لا يُحظر أبداً: عنوانٌ يُضاف يخرج من الحظر الآليّ
            $key === 'security.trusted_ips' => array_diff(self::words($now), self::words($was)) !== [],
            in_array($key, self::WITNESS, true) => $was !== '' && $now !== $was && (string) setting('auth.oidc_on', '0') === '1',
            // أيُّ قيمةٍ غيرِ الصفر تفتح الشبكةَ الداخلية كلَّها
            $key === 'monitor.allow_private' => ! $was && (bool) $now,
            $key === 'security.csp_script' => (self::CSP[strtolower($now)] ?? 1) < (self::CSP[strtolower($was)] ?? 1),
            default => false,
        };
    }

    /** @param ?int $floor أدنى ما تقبله الشيفرة، و`null` حيث الصفرُ بلا حدّ */
    private static function upTo(string $v, ?int $floor): int
    {
        return $floor === null && (int) $v <= 0 ? PHP_INT_MAX : max($floor ?? 1, (int) $v);
    }

    /** @return list<string> */
    private static function words(string $v): array
    {
        return preg_split('/[\s,،]+/u', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** سلّمُ المُدد كما يقرؤه `AlertEngine::autoblockSteps` @return list<int> */
    private static function minutes(string $v): array
    {
        $all = array_values(array_filter(array_map(intval(...), self::words($v)), fn (int $n) => $n >= 1));

        return $all === [] ? [15, 60, 1440] : $all;
    }

    /** أقصرت درجةٌ منه؟ وما بعد آخره مثلُ آخره @param list<int> $now @param list<int> $was */
    private static function shorter(array $now, array $was): bool
    {
        for ($i = 0, $n = max(count($now), count($was)); $i < $n; $i++) if (($now[$i] ?? end($now)) < ($was[$i] ?? end($was))) return true;

        return false;
    }

    /** @return list<string> */
    private static function watched(string $json): array
    {
        return array_keys(array_filter((array) json_decode($json, true), fn (mixed $m) => is_array($m) && ($m['until'] ?? null) === null));
    }
}
