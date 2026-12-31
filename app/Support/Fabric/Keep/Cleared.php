<?php

namespace App\Support\Fabric\Keep;

use App\Support\Fabric\Contracts\Covered;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **إلى أيِّ يومٍ أُزيل ما في نوعٍ بمدّة حفظه.** ما قبله ناقصٌ مهما قال المصدرُ إنه قُرئ: لا يُقال عنه صفر، ولا إنّ شيئاً لم
 * يصل. ولا يعود إلى الوراء بمدّةٍ أطول.
 */
final class Cleared
{
    private const TABLE = 'fabric_cleared';

    /** أوّلُ يومٍ بقي كلُّه، أو null حيث لم يُزَل شيء */
    public static function upTo(string $company, string $dataset): ?string
    {
        $day = self::isThere() ? DB::table(self::TABLE)->where('company_id', $company)->where('dataset', $dataset)->value('before_day') : null;

        return $day === null ? null : substr((string) $day, 0, 10);
    }

    public static function note(string $company, string $dataset, string $before): void
    {
        if (! self::isThere()) return;
        $at = CarbonImmutable::now()->toDateTimeString();
        $its = DB::table(self::TABLE)->where('company_id', $company)->where('dataset', $dataset);
        DB::table(self::TABLE)->insertOrIgnore(['company_id' => $company, 'dataset' => $dataset, 'before_day' => $before, 'cleared_at' => $at]);
        $its->where('before_day', '<', $before)->update(['before_day' => $before, 'cleared_at' => $at]);
    }

    /**
     * ما قُرئ من كلِّ مصدر، ومعه ما أُزيل بعد قراءته.
     *
     * @param  array<string, Covered>  $covers
     * @return array<string, Covered>
     */
    public static function on(string $company, string $dataset, array $covers): array
    {
        $before = $covers === [] ? null : self::upTo($company, $dataset);

        return $before === null ? $covers : array_map(static fn (Covered $one): Covered => $one->clearedBefore($before), $covers);
    }

    /** كودُ هذا الإصدار يعمل دقائقَ قبل هجرته */
    private static function isThere(): bool
    {
        return Schema::hasTable(self::TABLE);
    }
}
