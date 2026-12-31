<?php

namespace App\Support\Insights\Changes;

use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;

/**
 * جوابُ كاشف. وثلاثةٌ لا تختلط: لا شيءَ تغيّر، ولا يُعرف (بسببه)، ولا يُسأل (لا حدَّ كتبه المالك).
 *
 * `judged` أيُحكم به آليّاً؟ ما لم يكتمل استيرادُه أو في دفتره ثغرةٌ يُعرض ويُقال، ولا يرفع تنبيهاً ولا يُغلقه.
 */
final readonly class ChangeAnswer
{
    public const OK = 'ok';

    public const UNKNOWN = 'unknown';

    /** لا يُسأل: فلا تنبيهَ يبقى له */
    public const IDLE = 'idle';

    /**
     * @param  list<Change>  $changes  الأثقلُ أوّلاً
     * @param  list<string>  $notes
     */
    private function __construct(public string $state, public ?string $reason, public array $changes, public array $notes, public ?DateRange $period, public ?DateRange $against, public bool $judged)
    {
    }

    /** @param list<Change> $changes @param list<string> $notes */
    public static function found(array $changes, DateRange $period, ?DateRange $against, array $notes = [], bool $judged = true): self
    {
        usort($changes, fn (Change $a, Change $b) => $b->weight->compareTo($a->weight) ?: strcmp($a->subject, $b->subject));

        return new self(self::OK, null, $changes, array_values(array_unique($notes)), $period, $against, $judged);
    }

    /** @param list<string> $notes */
    public static function unknown(string $reason, ?DateRange $period = null, ?DateRange $against = null, array $notes = []): self
    {
        return new self(self::UNKNOWN, $reason, [], $notes, $period, $against, false);
    }

    public static function unavailable(string $code, ?string $detail, ?DateRange $period = null, ?DateRange $against = null): self
    {
        return self::unknown(Unavailable::text($code, $detail), $period, $against);
    }

    public static function idle(string $reason): self
    {
        return new self(self::IDLE, $reason, [], [], null, null, true);
    }
}
