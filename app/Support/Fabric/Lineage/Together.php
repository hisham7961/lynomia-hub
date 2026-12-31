<?php

namespace App\Support\Fabric\Lineage;

use App\Support\Fabric\Authority\Speaks;
use App\Support\Money\Money;

/**
 * ما يُجمع من المصادر، ولماذا لا يُجمع: بلا متكلمٍ معتمدٍ لكلِّ الأيّام لا رقمَ هنا، ويبقى قولُ كلِّ مصدرٍ وحدَه.
 */
final class Together
{
    public const TOLD = 'told';

    /** لا متكلمَ معتمداً لأيٍّ من هذه الأيّام */
    public const NOBODY = 'nobody';

    /** ولبعضها دون بعض */
    public const SOME_DAYS = 'some_days';

    /**
     * @param  list<Speaks>  $parts  من يتكلم في كلِّ يومٍ من أيّام السؤال
     * @param  list<Money>  $amounts  مبلغٌ لكلِّ عملة. فارغةً حيث لا يُجمع
     * @param  int  $facts  كم طلباً في المجموع
     * @param  int  $again  وكم طلباً ذكره معتمدٌ آخرُ فلم يُعدّ ثانية
     * @param  int  $asked  وكم طلباً في المجموع ينتظر جواباً: أهو وآخرُ فيه بيعٌ واحد؟ فقد يكون عُدّ مرّتين
     */
    public function __construct(public readonly string $state, public readonly array $parts, public readonly array $amounts = [], public readonly int $facts = 0, public readonly int $again = 0, public readonly int $asked = 0) {}

    /** @return list<Speaks> أيّامٌ بلا متكلم */
    public function silent(): array
    {
        return array_values(array_filter($this->parts, static fn (Speaks $one): bool => ! $one->isAnybody()));
    }

    /** لماذا لا رقم؟ null = هو هنا */
    public function why(): ?string
    {
        if ($this->state === self::TOLD) return null;
        $days = array_map(static fn (Speaks $one): string => $one->from === $one->to ? (string) $one->from : "من {$one->from} إلى {$one->to}", $this->silent());

        return $this->state === self::NOBODY ? 'لم يُعتمد متكلم لهذه الأيام، فلا يُجمع شيء ويُعرض كل مصدر وحده' : 'لا متكلم معتمد ' . implode('، و', $days) . '، فلا يُجمع شيء ويُعرض كل مصدر وحده';
    }
}
