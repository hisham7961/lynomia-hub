<?php

namespace App\Support\Research\Limits;

use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * **كم يُقرأ في اليوم:** للمنشأة كلِّها، ولكلِّ شركة، ولكلِّ موقع. الحكمُ والزيادةُ في جملةٍ واحدة في القاعدة، فلا يتجاوز عاملان معاً
 * حدّاً بقي منه واحد. وما رُدّ لا يزيد عدّاداً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Limits/{Consumption,FreeLimits}.php
 */
final class DayLimits
{
    public const TABLE = 'outside_counts';

    public const OF_COMPANIES = 'outside_company_limits';

    public const KEEP_DAYS = 90;

    public static function ready(): bool
    {
        return SchemaCache::hasTable(self::TABLE);
    }

    public static function all(): int
    {
        return max(0, min(100000, (int) setting('research.all_daily', 5000)));
    }

    public static function site(): int
    {
        return max(1, min(5000, (int) setting('research.site_daily', 300)));
    }

    public static function companyDefault(): int
    {
        return max(0, min(100000, (int) setting('research.company_daily', 1000)));
    }

    /** ما كتبه المالكُ لهذه الشركة، وإلا العامّ */
    public static function company(string $id): int
    {
        $own = SchemaCache::hasTable(self::OF_COMPANIES) ? DB::table(self::OF_COMPANIES)->where('company_id', $id)->value('a_day') : null;

        return $own === null ? self::companyDefault() : (int) $own;
    }

    /** يحجز طلباً واحداً من الحدود الثلاثة، كلِّها أو لا شيء */
    public static function take(string $site, ?string $companyId): bool
    {
        if (! self::ready()) return true;
        $of = ['all' => self::all()] + ($companyId === null ? [] : ['c:' . $companyId => self::company($companyId)]) + ['h:' . mb_substr($site, 0, 190) => self::site()];
        $day = today()->toDateString();
        DB::table(self::TABLE)->insertOrIgnore(array_map(static fn (string $s) => ['day' => $day, 'scope' => $s, 'used' => 0], array_keys($of)));
        try {
            DB::transaction(static function () use ($of, $day): void {
                foreach ($of as $scope => $most) {
                    if (DB::table(self::TABLE)->where('day', $day)->where('scope', $scope)->where('used', '<', $most)->increment('used') !== 1) throw new \OverflowException($scope);
                }
            });
        } catch (\OverflowException) {
            return false;
        }

        return true;
    }

    /** ما قُرئ اليوم @param list<string> $scopes @return array<string, int> */
    public static function used(array $scopes): array
    {
        $got = self::ready() ? DB::table(self::TABLE)->where('day', today()->toDateString())->whereIn('scope', $scopes)->pluck('used', 'scope')->all() : [];

        return array_map('intval', $got) + array_fill_keys($scopes, 0);
    }

    public static function prune(): int
    {
        return self::ready() ? DB::table(self::TABLE)->where('day', '<', today()->subDays(self::KEEP_DAYS)->toDateString())->delete() : 0;
    }
}
