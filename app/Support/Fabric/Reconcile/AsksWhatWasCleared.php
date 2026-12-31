<?php

namespace App\Support\Fabric\Reconcile;

use App\Support\Fabric\Keep\Cleared;
use Carbon\CarbonImmutable;

/**
 * لكلِّ نوعٍ مدّتُه: قد تذهب الدفعةُ ويبقى طلبُها. فما كان طرفُه الآخرُ في أيّامٍ أُزيلت لا يُقال عنه «لم يُدفع» ولا «لم يصل»،
 * وما اتّفق قبلها يبقى متّفقاً. والحالةُ التي لم تُغلق طرفاها هنا (`OpenCasesHold`)، فتُقارَن كما كانت.
 */
trait AsksWhatWasCleared
{
    /** @var array<string, string|false> */
    protected array $cleared = [];

    /** أأُزيل من أحد هذه الأنواع ما قد يكون الطرفَ الآخرَ لما وقع في هذا اليوم؟ @param list<string> $sets @param int $apart كم يوماً قد يسبقه */
    protected function isCleared(string $company, array $sets, string $day, int $apart = 1): bool
    {
        foreach ($sets as $set) {
            $before = $this->cleared["{$company} {$set}"] ??= Cleared::upTo($company, $set) ?? false;
            if ($before !== false && CarbonImmutable::parse(substr($day, 0, 10))->subDays($apart)->toDateString() < $before) return true;
        }

        return false;
    }
}
