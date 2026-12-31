<?php

namespace App\Support\Fabric\Lineage;

use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\Span;
use App\Support\Platform\BusinessDate;
use Carbon\CarbonImmutable;

/** إلى أين قُرئ مصدرٌ، بجملةٍ عن هذه الأيّام: رقمٌ من قراءةٍ ناقصةٍ يقول معه ما ينقصه */
final class Reach
{
    /** @return array{state: string, is_whole: ?bool, until: ?string, text: string, is_cleared: bool, aside: int} `is_whole` = null: لا أحدَ يقول */
    public static function of(Covered $it, Span $days): array
    {
        $tz = BusinessDate::tz();
        $from = CarbonImmutable::parse($days->from->toDateString(), $tz)->startOfDay();
        $to = CarbonImmutable::parse($days->to->toDateString(), $tz)->endOfDay();
        $at = static fn (CarbonImmutable $moment): string => $moment->setTimezone($tz)->format('Y-m-d H:i');
        $isWhole = $it->has($from, $to);
        $to = $to->startOfSecond();
        $text = match (true) {
            $it->isCleared($from) => "أُزيل ما قبل {$it->clearedBefore} بمدة الحفظ، فما كان قبله من هذه الأيام ليس هنا",
            $it->state === Covered::UNTOLD => 'لا يُعرف إلى أين قُرئ',
            $it->to === null => 'لم تكتمل قراءته بعد',
            $isWhole === true => 'قُرئ كاملاً حتى ' . $at($it->to),
            $it->to->lessThan($to) => 'قُرئ حتى ' . $at($it->to) . '، وما بعدها من هذه الأيام ليس هنا',
            $it->from !== null && $it->from->greaterThan($from) => 'يبدأ ما قُرئ منه في ' . $at($it->from) . '، وما قبلها من هذه الأيام ليس هنا',
            default => 'تنقص قراءته أيامٌ من هذه المدة',
        };

        return ['state' => $it->state, 'is_whole' => $isWhole, 'until' => $it->to === null ? null : $at($it->to), 'text' => $text, 'is_cleared' => $it->isCleared($from), 'aside' => $it->keptAside];
    }
}
