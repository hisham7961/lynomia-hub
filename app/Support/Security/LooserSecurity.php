<?php

namespace App\Support\Security;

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
        'security.inbound_require_timestamp', 'security.autoblock_enabled'];

    /** ومثلُها ما يعمل بلا أن يُكتب */
    private const GUARDS_FROM_THE_START = ['security.stepup_ops', 'security.stepup_credentials'];

    /** من يشهد لصاحب الحساب عند الدخول الخارجي: تبديلُه وهو يعمل يُدخل من يشهد له غيرُه */
    private const WITNESS = ['auth.oidc_issuer', 'auth.oidc_client_id'];

    private const CSP = ['off' => 0, 'report' => 1, 'enforce' => 2];

    /** @param string $was النافذةُ الآن، و`$now` المقصودة: والفارغةُ منهما صارت افتراضيَّها قبل أن تصل */
    public static function by(string $key, string $was, string $now): bool
    {
        return match (true) {
            in_array($key, self::GUARDS, true) => $was === '1' && $now !== '1',
            in_array($key, self::GUARDS_FROM_THE_START, true) => in_array($was, ['', '1'], true) && $now !== '1',
            $key === 'auth.oidc_on' => $was !== '1' && $now === '1',
            in_array($key, self::WITNESS, true) => $was !== '' && $now !== $was && (string) setting('auth.oidc_on', '0') === '1',
            // أيُّ قيمةٍ غيرِ الصفر تفتح الشبكةَ الداخلية كلَّها
            $key === 'monitor.allow_private' => ! $was && (bool) $now,
            $key === 'security.csp_script' => (self::CSP[strtolower($now)] ?? 1) < (self::CSP[strtolower($was)] ?? 1),
            default => false,
        };
    }
}
