<?php

namespace App\Support\Fabric\Identity;

use App\Support\Fabric\Intake\Tables;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * أشياءُ نوعٍ عند شركةٍ لها كاتبٌ واحدٌ في اللحظة: القواعدُ وهي تربط، أو شخصٌ وهو يقرّر. الثاني ينتظر ثم يجد ما فعله الأوّل.
 *
 * والدورُ صفُّ الإدخال نفسُه (`fabric_turns`)، ومكانَ المصدر فيه رقمُ الشركة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Turn.php (كان قفلاً استشاريّاً)
 */
final class Turn
{
    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function take(Tables $tables, string $company, string $kind, Closure $work): mixed
    {
        $tables->readyTurns($company, "things.{$kind}");

        return DB::transaction(static function () use ($tables, $company, $kind, $work): mixed {
            $tables->takeTurns($company, "things.{$kind}");

            return $work();
        }, 3);
    }
}
