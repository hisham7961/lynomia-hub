<?php

namespace App\Support\Marketing;

use App\Models\Company;
use App\Models\MarketingCampaign;
use App\Models\MarketingExperiment;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\SchemaCache;

/** **من يقرأ الحملاتِ والتجاربَ ومن يكتبها**: من يرى المنشوراتِ وما صُرف عليها. والفواتيرُ يقرؤها منها من يقرأ المالية */
final class MarketScope
{
    public const FEATURE = 'marketing.campaigns';

    /** لماذا لا يفتح هذا القسم؟ */
    public static function denied(?User $u): ?string
    {
        return match (true) {
            $u === null || hub_is_client($u) => 'هذا القسمُ لفريق المنشأة',
            ! hub_can($u, 'posts', 'v') => 'لا تملك رؤيةَ المنشورات',
            hub_field_mode($u, 'posts', 'spend') === 'hide' => 'ما صُرف على الإعلان محجوبٌ عن حسابك',
            ! ModuleGate::isWhole($u) => 'حسابُك محدودٌ بعملاءَ أو مشاريع، والحملاتُ على مستوى الشركة',
            default => null,
        };
    }

    /** @return array<string, string> */
    public static function companies(?User $u): array
    {
        if ($u === null || self::denied($u) !== null || ! SchemaCache::hasTable('marketing_experiments')) return [];
        $on = CompanyFeatures::onlyEnabled(self::FEATURE, hub_company_ids($u));

        return $on === [] ? [] : Company::query()->whereIn('id', $on)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /** الحملةُ إن كانت لشركةٍ يصلها، وإلا null: غائبةٌ أو لغيره، والجوابُ واحد */
    public static function campaign(?User $u, string $id): ?MarketingCampaign
    {
        $on = array_keys(self::companies($u));

        return $on === [] ? null : MarketingCampaign::query()->tap(fn ($q) => $q->whereIn('company_id', $on))->find($id);
    }

    public static function experiment(?User $u, string $id): ?MarketingExperiment
    {
        $on = array_keys(self::companies($u));

        return $on === [] ? null : MarketingExperiment::query()->tap(fn ($q) => $q->whereIn('company_id', $on))->find($id);
    }

    /** في هذه الشركة، وبلا شركةٍ: في واحدةٍ على الأقلّ. بدوره، أو بمنحته فيها */
    public static function mayWrite(User $u, ?string $company = null): bool
    {
        return self::denied($u) === null && CompanyAuthority::inAny($u, 'posts', 'e', $company) && ! hub_needs_approval($u, 'posts', 'e') && hub_field_mode($u, 'posts', 'spend') === '';
    }
}
