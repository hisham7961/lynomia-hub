<?php

namespace App\Support\Connect\Build;

use App\Models\Connect\ConnectManifest;
use App\Models\Connect\ConnectProposal;
use App\Models\User;
use App\Support\Access\AccountHands;
use App\Support\Connect\Life\Keepers;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;

/**
 * **من يكتب موصلاً ومن يقرؤه ومن يعتمده**: حيث يدير حساباتِ المصادر ({@see Keepers})، وفُعِّلت `connect.build` لتلك الشركة.
 * ولا حقَّ جديد: من يعتمد هو من يدير ولم يكتب.
 */
final class Writers
{
    /** لماذا لا تُفتح له الشاشة؟ null = تُفتح */
    public static function denied(?User $user): ?string
    {
        return Keepers::denied($user) ?? (SchemaCache::hasTable('connect_manifests') ? null : 'كتابة الموصلات غير جاهزة بعد: لم يُستكمل تحديث قاعدة البيانات');
    }

    /** @param  list<string>|null  $only  @return list<string> */
    public static function companies(?User $user, ?array $only = null): array
    {
        return self::denied($user) === null ? CompanyFeatures::onlyEnabled(WrittenManifests::FEATURE, Keepers::companies($user, $only)) : [];
    }

    /** @param  list<string>|null  $only  @return list<string> */
    public static function readers(?User $user, ?array $only = null): array
    {
        return self::denied($user) === null ? CompanyFeatures::onlyEnabled(WrittenManifests::FEATURE, Keepers::readers($user, $only)) : [];
    }

    public static function holds(?User $user, string $company): bool
    {
        return self::companies($user, [$company]) !== [];
    }

    /** النسخةُ لمن يراها، أو ٤٠٤ */
    public static function version(?User $user, int $id, bool $isToChange = false): ConnectManifest
    {
        $one = self::denied($user) === null ? ConnectManifest::query()->find($id) : null;

        return $one !== null && self::reaches($user, $one->company_id, $isToChange) ? $one : abort(404);
    }

    public static function proposal(?User $user, int $id, bool $isToChange = false): ConnectProposal
    {
        $one = self::denied($user) === null ? ConnectProposal::query()->find($id) : null;

        return $one !== null && self::reaches($user, $one->company_id, $isToChange) ? $one : abort(404);
    }

    private static function reaches(?User $user, string $company, bool $isToChange): bool
    {
        return ($isToChange ? self::companies($user, [$company]) : self::readers($user, [$company])) !== [];
    }

    /**
     * أفي هذه الشركة شخصٌ آخرُ يعتمد ما كتبه هؤلاء؟ يُسأل عنه قبل التسليم: شركةٌ بشخصٍ واحدٍ تبقى مسودّتُها مسودّة، ولا يُخفَّف الشرطُ لها.
     *
     * @param  list<string>  $authors
     */
    public static function hasAnother(string $company, array $authors): bool
    {
        $all = User::query()->with('role')->where('status', User::STATUS_ACTIVE)->whereNotIn('id', $authors)->orderBy('id')->get()
            ->filter(static fn (User $one): bool => hub_can($one, Keepers::MODULE, Keepers::KEY));
        if ($all->isEmpty()) return false;
        $people = AccountHands::people([...$all->pluck('id')->map(strval(...))->all(), ...$authors]);

        return $all->contains(static fn (User $one): bool => self::holds($one, $company) && TwoPeople::samePerson($one, $authors, $people) === null);
    }
}
