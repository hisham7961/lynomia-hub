<?php

namespace App\Support\Connect\Build;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectManifest;
use App\Support\Connect\Contracts\GivesManifests;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Builder;

/**
 * الموصلاتُ المكتوبةُ هنا لمن يقرأ بها: موصلاتُ الشركة نفسِها، وما شاركه المالكُ من شركةٍ أخرى. وما اعتُمد هو ما يُعطى: يُقابَل النصُّ
 * ببصمته وببصمة ما رآه من اعتمد، في كلِّ مرّة. وحيث أُطفئت القدرةُ لا يُعطى شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Build/WrittenManifests.php
 */
final class WrittenManifests implements GivesManifests
{
    public const FEATURE = 'connect.build';

    public function origin(): string
    {
        return ConnectAccount::WRITTEN;
    }

    public function all(?string $company = null): array
    {
        return $company === null ? [] : $this->ofAll([$company]);
    }

    /**
     * ما يصل إليه مجموعُ شركات، بسؤالٍ واحد.
     *
     * @param  list<string>|null  $companies  وnull = كلُّ شركةٍ مفعَّلة
     * @return list<array<string, mixed>>
     */
    public function ofAll(?array $companies): array
    {
        $companies = self::on($companies);
        if ($companies === []) return [];
        $all = self::within($companies)->where('state', ConnectManifest::IN_FORCE);
        $told = [];
        foreach ($all->orderBy('key')->orderBy('id')->get() as $one) if (self::isAsApproved($one)) $told[] = $one->told;

        return $told;
    }

    /** من لا يسمّي نسخةً يبدأ بالقائمة أو بلا شيء: ما حلّت محلَّه أخرى أو رُجع عنه لمن هو عليه من الحسابات وحدَه */
    public function find(string $provider, ?int $version, string $company): ?array
    {
        if (self::on([$company]) === []) return null;
        $those = self::within([$company])->where('key', $provider);
        $version === null ? $those->where('state', ConnectManifest::IN_FORCE) : $those->where('version', $version)->whereIn('state', ConnectManifest::USED);
        $one = $those->orderByDesc('version')->first();

        return $one !== null && self::isAsApproved($one) ? $one->told : null;
    }

    /** أهذه هي الكلماتُ التي اعتمدها شخصٌ لم يكتب فيها؟ */
    public static function isAsApproved(ConnectManifest $one): bool
    {
        return self::isAsWritten($one) && hash_equals($one->digest, (string) $one->approved_digest)
            && $one->decided_by !== null && $one->decided_by !== $one->written_by && ! in_array($one->decided_by, $one->authors, true);
    }

    public static function isAsWritten(ConnectManifest $one): bool
    {
        return hash_equals($one->digest, self::digestOf($one->told)) && ($one->told['key'] ?? null) === $one->key && ($one->told['version'] ?? null) === $one->version;
    }

    /** @param  array<string, mixed>  $told */
    public static function digestOf(array $told): string
    {
        return hash('sha256', json_encode($told, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  list<string>  $companies
     * @return Builder<ConnectManifest>
     */
    private static function within(array $companies): Builder
    {
        return ConnectManifest::query()->where(static fn (Builder $its) => $its->whereNotNull('shared_at')->orWhereIn('company_id', $companies));
    }

    /**
     * @param  list<string>|null  $companies
     * @return list<string>
     */
    private static function on(?array $companies): array
    {
        return SchemaCache::hasTable('connect_manifests') ? CompanyFeatures::onlyEnabled(self::FEATURE, $companies) : [];
    }
}
