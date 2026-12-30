<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\User;
use App\Support\Ai\Center\AiAccess;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Builder;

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
        return ! hub_is_client($u) && Acting::inCompany($u, (string) $d->company_id) && (AiAccess::canView($u) || self::answers($u, $d) || self::asked($u, $d));
    }

    /** شروطٌ تنتظر موافقتَه هو: يفتحها قبل أن يصير مسؤولاً */
    public static function asked(User $u, AiDeployment $d): bool
    {
        return $d->state !== 'retired' && AiDeploymentVersion::query()->where('deployment_id', $d->id)->where('state', 'draft')->where('responsible_user_id', $u->id)->exists();
    }

    /**
     * ما يخصّ هذا القارئَ وحدَه: مسؤولٌ عنه الآن أو مسؤولٌ في مسودةٍ تنتظر
     *
     * @return Builder<AiDeployment>
     */
    public static function his(User $u): Builder
    {
        return AiDeployment::query()->where(fn ($q) => $q->where('responsible_user_id', $u->id)
            ->orWhereIn('id', AiDeploymentVersion::query()->where('state', 'draft')->where('responsible_user_id', $u->id)->select('deployment_id')));
    }

    public static function seesCost(User $u, AiDeployment $d): bool
    {
        return self::sees($u, $d) && (AiAccess::canSeeCost($u) || self::answers($u, $d));
    }

    /** أيُفتح له القسم؟ من يطّلع على مركز الذكاء، ومن هو مسؤولٌ عن موظفٍ رقميّ أو تنتظره شروطُه */
    public static function open(?User $u): bool
    {
        if ($u === null || hub_is_client($u) || ! SchemaCache::hasTable('ai_deployments')) return false;

        return AiAccess::canView($u) || self::his($u)->where('state', '!=', 'retired')->exists();
    }
}
