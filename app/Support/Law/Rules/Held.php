<?php

namespace App\Support\Law\Rules;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Rules/{HeldSet,SetCompleteness}.php
 *
 * ما نعرفه عن سؤالٍ تسأله القاعدة. والقائمةُ المفتوحةُ حدٌّ أدنى: ما فيها موجود، وما ليس فيها قد يكون موجوداً ولم يُكتب
 */
final readonly class Held
{
    public const HELD = 'held';

    public const MISSING = 'missing';

    /** فيه شيءٌ ولا نعرف أيُّه: قيمتان لسؤالٍ عن واحدة، أو قيمةٌ لا تُقرأ، أو سؤالٌ لم يُجَب. ليس مكتوباً ولا غيرَ مكتوب */
    public const UNCLEAR = 'unclear';

    /** محجوبٌ عن هذا القارئ، فلا يُحسب له به حكم */
    public const HIDDEN = 'hidden';

    /** @param list<?string> $values وnull عضوٌ لا تُعرف قيمتُه @param list<string> $grades درجاتُ ما بُني عليه (`LegalEntityFact::GRADES`، و`said` لما كُتب الآن) */
    private function __construct(public string $state, public array $values = [], public bool $closed = true, public ?string $unit = null, public array $grades = [], public ?string $why = null)
    {
    }

    /** @param list<string> $grades */
    public static function one(string $value, ?string $unit = null, array $grades = []): self
    {
        return new self(self::HELD, [$value], true, $unit, $grades);
    }

    /** @param list<?string> $values @param list<string> $grades */
    public static function set(array $values, bool $closed, array $grades = []): self
    {
        return $values === [] && ! $closed ? self::missing('لم يُكتب منها شيءٌ في الملف') : new self(self::HELD, $values, $closed, null, $grades);
    }

    public static function missing(string $why): self
    {
        return new self(self::MISSING, why: $why);
    }

    public static function unclear(string $why): self
    {
        return new self(self::UNCLEAR, why: $why);
    }

    /** ما ينقص ليُعرف الجواب، لسؤالٍ أجاب «لا نعرف» */
    public function gap(): string
    {
        return $this->why ?? match (true) {
            in_array(null, $this->values, true) => 'منها ما لم تُكتب قيمتُه',
            ! $this->closed => 'قد يكون منها ما لم يُكتب',
            default => 'لا يُقاس بما تسأل به القاعدة: عملةٌ غيرُها أو قيمةٌ لا تُقرأ',
        };
    }

    public static function hidden(): self
    {
        return new self(self::HIDDEN, why: 'محجوبٌ عن حسابك');
    }
}
