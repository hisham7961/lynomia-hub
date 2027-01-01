<?php

namespace App\Support\Law\Rules;

use App\Models\LawQualified;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\ModuleGate;

/**
 * بابُ القواعد القانونية. القاعدةُ عن دولةٍ لا عن شركة، فيقرؤها من يقرأ الملفَّ القانونيَّ لشركةٍ مفعَّلة، ويكتبها من يكتبه.
 * والحكمُ على كيانٍ يمرّ بباب الكيان (`EntityScope`) أولاً، ثم بشركةٍ مفعَّلةٍ من الشركات التي يصله منها.
 */
final class RuleScope
{
    public const FEATURE = 'law.rules';

    /** اعتمادُ القاعدة بعد توقيع المؤهَّل، وتسجيلُ المؤهَّلين */
    public const APPROVE = 'lawRules';

    public static function isOn(): bool
    {
        return ModuleGate::on(self::FEATURE) !== [];
    }

    public static function denied(?User $u): ?string
    {
        return match (true) {
            $u === null || hub_is_client($u) => 'القواعدُ القانونية لفريق المنشأة',
            ! self::isOn() => 'القواعدُ القانونية غيرُ مفعَّلةٍ لأيِّ شركة',
            CompanyFeatures::onlyEnabled(self::FEATURE, EntityScope::companyIds($u)) === [] => 'القواعدُ القانونية لمن يقرأ الملفَّ القانونيَّ لشركةٍ مفعَّلة',
            default => null,
        };
    }

    public static function reads(?User $u): bool
    {
        return self::denied($u) === null;
    }

    /** يكتب المسودةَ ومصدرَها */
    public static function writes(?User $u): bool
    {
        return self::reads($u) && ! EntityScope::isQueued($u) && hub_can($u, 'companies', EntityScope::WRITE);
    }

    public static function approves(?User $u): bool
    {
        return self::reads($u) && hub_can($u, 'companies', self::APPROVE);
    }

    /** تأهيلُه القائمُ لهذه الدولة */
    public static function qualification(?User $u, string $country): ?LawQualified
    {
        return $u === null || ! self::reads($u) ? null : LawQualified::standing()->where('country', $country)->where('user_id', $u->id)->orderBy('id')->get()->get(0);
    }

    /** أله كيانٌ يقرأ حكمَ القواعد عليه؟ من شركته، أو بمنحةٍ على كيانٍ بعينه */
    public static function judgesAny(User $u): bool
    {
        if (! self::isOn() || EntityScope::denied($u) !== null) return false;
        foreach (EntityScope::query($u)->orderBy('id')->lazy(50) as $e) if (self::judges($u, $e)) return true;

        return false;
    }

    /** أيقرأ حكمَ القواعد على هذا الكيان؟ يُسأل بعد `EntityScope::find` */
    public static function judges(User $u, LegalEntity $e): bool
    {
        if (! self::isOn()) return false;
        $open = EntityScope::openCompanies($e);
        // لم يُربط بشركةٍ بعد: تكفي شركةٌ مفعَّلةٌ من شركاته
        if ($open === []) return hub_is_owner($u) || self::reads($u);
        $on = CompanyFeatures::onlyEnabled(self::FEATURE, $open);

        return $on !== [] && (hub_is_owner($u) || EntityScope::opensBy($u, $on) || EntityScope::grantOf($u, $e) !== null);
    }
}
