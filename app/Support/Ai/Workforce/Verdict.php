<?php

namespace App\Support\Ai\Workforce;

/** حكمٌ على فعلٍ واحدٍ الآن. `null` في الرمز = يجوز */
final readonly class Verdict
{
    private function __construct(public ?string $code, public string $why)
    {
    }

    public static function yes(): self
    {
        return new self(null, '');
    }

    public static function no(string $code, string $why): self
    {
        return new self($code, $why);
    }

    public function ok(): bool
    {
        return $this->code === null;
    }

    /** منعٌ يزول بقرارِ إنسانٍ في مكانه (رفعُ إيقافٍ أو تفعيلُ القدرة) فتُستأنف الجولةُ من حيث وقفت */
    public function pauses(): bool
    {
        return in_array($this->code, ['held', 'off'], true);
    }

    /** منعٌ يخصّ ما طلبه النموذجُ وحدَه: يُقال له ويُكمل بما يجوز */
    public function onlyThisAct(): bool
    {
        return in_array($this->code, ['never', 'unknown_act', 'terms', 'level', 'skill'], true);
    }
}
