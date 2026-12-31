<?php

namespace App\Support\Fabric\Lineage;

use App\Support\Fabric\Contracts\Covered;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/** ما قاله مصدرٌ واحدٌ في رقمٍ لهذه الأيّام. مبالغُه بعملاتها، ولا تُجمع مع مبالغِ مصدرٍ آخرَ إلا بمتكلمٍ معتمد. */
final class Voice
{
    /** معتمدٌ لكلِّ الأيّام */
    public const SPEAKS = 'speaks';

    /** ولبعضها */
    public const PARTLY = 'partly';

    /** اعتُمد غيرُه: يُعرض باسمه ولا يدخل المجموع */
    public const BESIDE = 'beside';

    /** لم يُعتمد أحد */
    public const ALONE = 'alone';

    public const STANDINGS = [self::SPEAKS => 'معتمد', self::PARTLY => 'معتمد في بعض هذه الأيام', self::BESIDE => 'لا يدخل المجموع', self::ALONE => 'وحده'];

    /**
     * @param  list<Money>  $amounts  مبلغٌ لكلِّ عملة
     * @param  ?CarbonImmutable  $takenAt  متى دخل آخرُ ما عُدّ هنا
     * @param  ?int  $booked  كم منها له أمرٌ في أودو رُبط به. null = لا تُقرأ مرآةُ أودو لهذه الشركة
     * @param  bool  $isLater  أُسند إلى الشركة بعد القرار، فلم يُسأل عنه فيه
     * @param  ?string  $until  آخرُ يومٍ له، لمن انتهى
     */
    public function __construct(
        public readonly string $source,
        public readonly string $name,
        public readonly string $provider,
        public readonly string $dataset,
        public readonly int $facts,
        public readonly array $amounts,
        public readonly ?CarbonImmutable $takenAt,
        public readonly Covered $covered,
        public readonly string $standing = self::ALONE,
        public readonly ?int $booked = null,
        public readonly bool $isLater = false,
        public readonly ?string $until = null,
    ) {}
}
