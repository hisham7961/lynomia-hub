<?php

namespace App\Support\Insights\Strategy;

use App\Models\Company;
use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanVersion;
use App\Models\User;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\TwoPeople;

/**
 * من يقرأ خطةَ الشركة ومن يكتبها ومن يعتمدها. الصلاحيةُ صلاحيةُ الأهداف (`okrs`)، والقدرةُ لكلِّ شركة.
 * والخطةُ على مستوى الشركة كلِّها، فلا يقرؤها من عُزل على مشاريع أو عملاء.
 */
final class PlanAccess
{
    public const FEATURE = 'strategy.plans';

    /** لماذا لا يقرأ هذا الحسابُ الخطط؟ null = يقرؤها في شركاته */
    public static function denied(?User $u): ?string
    {
        if ($u === null || hub_is_client($u)) return 'الخطةُ لفريق المنشأة';
        if (! hub_can($u, 'okrs', 'v')) return 'لا تملك رؤيةَ الأهداف';
        if (hub_client_ids($u) !== null || hub_scoped($u)) return 'حسابُك محدودٌ بعملاءَ أو مشاريع، والخطةُ على مستوى الشركة';

        return null;
    }

    /** @param list<string>|null $only @return list<string> */
    public static function companyIds(?User $u, ?array $only = null): array
    {
        if (self::denied($u) !== null) return [];
        $mine = hub_company_ids($u);
        if ($only !== null) $mine = $mine === null ? array_values($only) : array_values(array_intersect($mine, $only));

        return CompanyFeatures::onlyEnabled(self::FEATURE, $mine);
    }

    /** @return array<string, string> المعرّفُ ⇒ الاسم */
    public static function companies(?User $u): array
    {
        return Company::query()->whereIn('id', self::companyIds($u))->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    public static function mayRead(?User $u, string $companyId): bool
    {
        return self::companyIds($u, [$companyId]) !== [];
    }

    public static function mayWrite(?User $u, string $companyId): bool
    {
        return $u !== null && hub_can($u, 'okrs', 'e') && self::mayRead($u, $companyId);
    }

    /** يعتمد من يحمل رايةَ الاعتماد ولم يكتب في النسخة. والمالكُ مستثنى، واستثناؤه يُسجَّل */
    public static function mayDecide(?User $u, Plan $p, PlanVersion $v): bool
    {
        return $u !== null && TwoPeople::isPerson($u) && self::mayWrite($u, (string) $p->company_id) && hub_flag($u, 'approve')
            && (hub_is_owner($u) || ! self::wrote($u, $v));
    }

    /** ما يمنع من يقرّر من **اعتمادها**: حسابُه وحسابُ من كتبها لشخصٍ واحد. وله أن يعيدها للتعديل */
    public static function whyNotApprove(User $u, PlanVersion $v): ?string
    {
        return ($one = TwoPeople::oneOf($u, self::writers($v))) === null ? null : ApprovalWords::of($one);
    }

    public static function wrote(User $u, PlanVersion $v): bool
    {
        return in_array((string) $u->id, self::writers($v), true);
    }

    /** @return list<string> */
    private static function writers(PlanVersion $v): array
    {
        return array_values(array_map('strval', array_filter([...(array) $v->writers, $v->submitted_by])));
    }

    /** الخطةُ لمن يقرؤها، أو ٤٠٤ بلا فرقٍ بين غيابها ومنعها */
    public static function plan(?User $u, string $id): Plan
    {
        $p = Plan::query()->find($id);
        abort_if($p === null || ! self::mayRead($u, (string) $p->company_id), 404);

        return $p;
    }

    /** ميزانيةُ المبادرة وأرقامُ الورقة تتبع ميزانيةَ المشروع في الحجب */
    public static function seesMoney(?User $u): bool
    {
        return $u !== null && hub_can($u, 'projects', 'v') && hub_field_mode($u, 'projects', 'budget') !== 'hide';
    }
}
