<?php

namespace App\Support\Fabric\Contracts;

use Carbon\CarbonImmutable;

/**
 * إلى أين قُرئ مصدرٌ في نوعٍ واحد: ما قُرئ كاملاً لا غير. بين `from` و`to` كلُّه، عدا الثغرات. ومن يقول رقماً لهذه
 * الأيّام يقول معه ما ينقصها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/Covered.php
 */
final class Covered
{
    /** لا أحدَ يقول إلى أين قُرئ */
    public const UNTOLD = 'untold';

    /** لم يختر أحدٌ هذا النوعَ من المصدر، أو ليس في بيانه */
    public const NOT_READ = 'not_read';

    /** مفتوحٌ ولم يُقرأ كاملاً بعد. و`why` يقول لماذا إن جُرّب */
    public const NEVER = 'never';

    public const WHOLE = 'whole';

    /** ينقص شيءٌ بين أوّل يومٍ وآخره */
    public const HOLES = 'holes';

    /** ما هنا كامل، ومضى عليه أكثرُ ممّا ينبغي */
    public const LATE = 'late';

    /** انقطعت القراءةُ الأخيرة، فما استجدّ بعد `to` ليس هنا */
    public const PARTIAL = 'partial';

    /** لم يعد يُقرأ، أو لا أحدَ يأذن به الآن. وما قُرئ يبقى */
    public const HALTED = 'halted';

    public const STATES = [self::UNTOLD, self::NOT_READ, self::NEVER, self::WHOLE, self::HOLES, self::LATE, self::PARTIAL, self::HALTED];

    /**
     * @param  ?CarbonImmutable  $from  فارغةً و`$to` مقولة: من أوّل ما يعطيه المصدر
     * @param  list<array{from: CarbonImmutable, to: CarbonImmutable}>  $holes
     * @param  ?CarbonImmutable  $askedAt  آخرُ محاولةٍ مهما كان منها
     * @param  ?CarbonImmutable  $wholeAt  آخرُ ما بلغ آخرَه
     * @param  ?CarbonImmutable  $toldAt  أحدثُ لحظةٍ أعطاها المصدرُ لشيء
     * @param  ?int  $lag  ثوانٍ منذ `$to`
     * @param  int  $keptAside  صفوفٌ رُدّت وتنتظر شخصاً
     */
    public function __construct(
        public readonly string $source,
        public readonly string $dataset,
        public readonly string $state,
        public readonly ?CarbonImmutable $from = null,
        public readonly ?CarbonImmutable $to = null,
        public readonly array $holes = [],
        public readonly ?CarbonImmutable $askedAt = null,
        public readonly ?CarbonImmutable $wholeAt = null,
        public readonly ?CarbonImmutable $toldAt = null,
        public readonly ?int $lag = null,
        public readonly int $keptAside = 0,
        public readonly ?int $everyMinutes = null,
        public readonly ?string $why = null,
    ) {}

    /** أقُرئ كلُّ ما في هذه الأيّام؟ null = لا أحدَ يقول */
    public function has(CarbonImmutable $from, CarbonImmutable $to): ?bool
    {
        if ($this->state === self::UNTOLD) return null;
        if ($this->to === null || $this->to->lessThan($to) || ($this->from !== null && $this->from->greaterThan($from))) return false;
        foreach ($this->holes as $hole) if (! $hole['to']->lessThan($from) && ! $hole['from']->greaterThan($to)) return false;

        return true;
    }
}
