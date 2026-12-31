<?php

namespace App\Support\Fabric\Authority;

/**
 * من يُعتمد قولُه في أيّامٍ متّصلة، وبأيِّ قرار. بلا مصادرَ: لا متكلم في هذه الأيّام.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Authority/Speaks.php
 */
final class Speaks
{
    /**
     * @param  ?string  $from  فارغةً: منذ البداية
     * @param  ?string  $to  آخرُ يوم، وفارغةً: حتى قرارٍ آخر
     * @param  list<string>  $sources  الأسبقُ أوّلاً
     * @param  ?int  $version  فارغةً: لم يقرّر أحد
     * @param  bool  $isOver  قُرّر لمصادرَ لم يبقَ منها أحدٌ في هذه الأيّام
     */
    public function __construct(
        public readonly ?string $from,
        public readonly ?string $to,
        public readonly array $sources = [],
        public readonly ?int $version = null,
        public readonly ?string $because = null,
        public readonly ?string $by = null,
        public readonly ?string $at = null,
        public readonly bool $isOver = false,
    ) {}

    public function isAnybody(): bool
    {
        return $this->sources !== [];
    }

    /** القرارُ نفسُه لبعض أيّامه */
    public function between(?string $from, ?string $to): self
    {
        return new self($from, $to, $this->sources, $this->version, $this->because, $this->by, $this->at, $this->isOver);
    }

    /** وبلا أحدٍ بعد أن ذهب آخرُ مصادره */
    public function withNobodyLeft(): self
    {
        return new self($this->from, $this->to, [], $this->version, $this->because, $this->by, $this->at, true);
    }

    public function holdsOn(string $day): bool
    {
        return ($this->from === null || $this->from <= $day) && ($this->to === null || $day <= $this->to);
    }

    /** أيبقى كلُّ يومٍ لمن هو له؟ @param list<self> $these @param list<self> $those */
    public static function areAlike(array $these, array $those): bool
    {
        $plain = static function (array $parts): array {
            $its = [];
            foreach ($parts as $one) {
                $last = array_key_last($its);
                if ($last !== null && $its[$last][2] === $one->sources) $its[$last][1] = $one->to;
                else $its[] = [$one->from, $one->to, $one->sources];
            }

            return $its;
        };

        return $plain($these) === $plain($those);
    }
}
