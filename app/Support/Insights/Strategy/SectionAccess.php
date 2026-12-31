<?php

namespace App\Support\Insights\Strategy;

use App\Models\Company;
use App\Models\User;
use App\Support\Platform\CompanyFeatures;

/**
 * بابُ كلِّ قسمٍ من الاستراتيجية: قدرتُه لكلِّ شركة، والوحدةُ التي يُقرأ ويُكتب بحقِّها. ما فيها على مستوى الشركة
 * كلِّها، فلا يقرؤه من عُزل على مشاريع أو عملاء.
 */
final class SectionAccess
{
    public const PLANS = PlanAccess::FEATURE;

    /** المنافسون والأسواق وما نراقبه */
    public const MARKET = 'strategy.market';

    /** المواقعُ والحساباتُ والعلامات */
    public const PRESENCE = 'strategy.presence';

    /** قيمةُ التحسينات، وأين يقف العمل */
    public const VALUE = 'strategy.value';

    /** مقارناتُ المجموعة وخياراتُ رأس المال */
    public const GROUP = 'strategy.group';

    /** القسمُ ⇒ وحدتُه، وما يُقال لمن لا يقرؤها، واسمُه، وما يُقال لمن يقرأ ولا يكتب */
    private const DOORS = [
        self::PLANS => ['okrs', 'لا تملك رؤيةَ الأهداف', 'الخطةُ', 'الكتابةُ هنا لمن يعدّل الأهداف في هذه الشركة'],
        self::MARKET => ['competitors', 'لا تملك رؤيةَ المنافسين', 'متابعةُ السوق', 'الكتابةُ هنا لمن يعدّل المنافسين في هذه الشركة'],
        self::PRESENCE => ['websites', 'لا تملك رؤيةَ المواقع', 'الحضورُ الرقمي', 'الكتابةُ هنا لمن يعدّل المواقع في هذه الشركة'],
        self::VALUE => ['okrs', 'لا تملك رؤيةَ الأهداف', 'القيمةُ والعمليات', 'الكتابةُ هنا لمن يعدّل الأهداف في هذه الشركة'],
        self::GROUP => ['okrs', 'لا تملك رؤيةَ الأهداف', 'خياراتُ رأس المال', 'الكتابةُ هنا لمن يعدّل الأهداف في هذه الشركة'],
    ];

    /** لماذا لا يقرأ هذا الحسابُ القسم؟ null = يقرؤه في شركاته */
    public static function denied(string $section, ?User $u): ?string
    {
        [$module, $no, $what] = self::DOORS[$section];
        if ($u === null || hub_is_client($u)) return $what . ' لفريق المنشأة';
        if (! hub_can($u, $module, 'v')) return $no;
        if (hub_client_ids($u) !== null || hub_scoped($u)) return 'حسابُك محدودٌ بعملاءَ أو مشاريع، و' . $what . ' على مستوى الشركة';

        return null;
    }

    public static function module(string $section): string
    {
        return self::DOORS[$section][0];
    }

    /** الشركاتُ التي يقرأ فيها القسمَ الآن @param list<string>|null $only @return list<string> */
    public static function companyIds(string $section, ?User $u, ?array $only = null): array
    {
        if (self::denied($section, $u) !== null) return [];
        $mine = hub_company_ids($u);
        if ($only !== null) $mine = $mine === null ? array_values($only) : array_values(array_intersect($mine, $only));

        return CompanyFeatures::onlyEnabled($section, $mine);
    }

    /** @return array<string, string> المعرّفُ ⇒ الاسم */
    public static function companies(string $section, ?User $u): array
    {
        return Company::query()->whereIn('id', self::companyIds($section, $u))->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /** أيُعرض القسمُ على هذا الحساب؟ للمالك دائماً: هو من يفعّله */
    public static function offers(string $section, User $u): bool
    {
        return self::denied($section, $u) === null && (hub_is_owner($u) || self::companyIds($section, $u) !== []);
    }

    public static function mayRead(string $section, ?User $u, string $companyId): bool
    {
        return self::companyIds($section, $u, [$companyId]) !== [];
    }

    public static function mayWrite(string $section, ?User $u, string $companyId): bool
    {
        return $u !== null && hub_can($u, self::module($section), 'e') && self::mayRead($section, $u, $companyId);
    }

    /** قبل كلِّ كتابة: ٤٠٤ لمن لا يقرأ القسمَ في هذه الشركة، و٤٠٣ لمن يقرؤه ولا يعدّل وحدتَه */
    public static function demandWrite(string $section, User $u, string $companyId): void
    {
        abort_unless(self::mayRead($section, $u, $companyId), 404);
        abort_unless(self::mayWrite($section, $u, $companyId), 403, self::DOORS[$section][3]);
    }
}
