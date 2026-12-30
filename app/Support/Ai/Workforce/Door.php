<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\User;
use App\Support\Ai\Center\AiAccess;
use App\Support\Platform\SchemaCache;

/** **من يرى الموظفين الرقميين ومن يديرهم** — مرّةً واحدةً للويب والجوال */
final class Door
{
    /** المسؤولُ عنه الآن (بالنسخة السارية) */
    public static function answers(User $u, AiDeployment $d): bool
    {
        return (string) $d->responsible_user_id === (string) $u->id && Acting::inCompany($u, (string) $d->company_id);
    }

    public static function manages(User $u, string $companyId): bool
    {
        return AiAccess::canManage($u) && Acting::inCompany($u, $companyId);
    }

    public static function managesAll(User $u): bool
    {
        return AiAccess::canManage($u) && hub_company_ids($u) === null;
    }

    public static function runs(User $u, AiDeployment $d): bool
    {
        return self::manages($u, (string) $d->company_id) || self::answers($u, $d);
    }

    public static function sees(User $u, AiDeployment $d): bool
    {
        return ! hub_is_client($u) && Acting::inCompany($u, (string) $d->company_id) && (AiAccess::canView($u) || self::answers($u, $d));
    }

    public static function seesCost(User $u, AiDeployment $d): bool
    {
        return self::sees($u, $d) && (AiAccess::canSeeCost($u) || self::answers($u, $d));
    }

    /** أيُفتح له القسم؟ من يطّلع على مركز الذكاء، ومن هو مسؤولٌ عن موظفٍ رقميّ */
    public static function open(?User $u): bool
    {
        if ($u === null || hub_is_client($u) || ! SchemaCache::hasTable('ai_deployments')) return false;

        return AiAccess::canView($u) || AiDeployment::query()->where('responsible_user_id', $u->id)->where('state', '!=', 'retired')->exists();
    }
}
