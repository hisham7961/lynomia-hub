<?php

namespace App\Support\Fabric\Datasets;

/**
 * لما يدوم، كاشتراكٍ أو نزاع: ما دام في إحدى هذه الحالات لم ينتهِ، وعمرُه عمرُ نهايته.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Datasets/GoesOn.php
 */
final class GoesOn
{
    /**
     * @param  string  $field  الحقلُ الذي يقول حالَه
     * @param  list<string>  $states  الحالاتُ التي لم ينتهِ فيها
     * @param  list<string>  $ends  الحقولُ التي تقول متى انتهى، وأوّلُ ما قيل منها
     */
    public function __construct(public readonly string $field, public readonly array $states, public readonly array $ends) {}

    /** @param array<string, mixed> $body */
    public function isOn(array $body): bool
    {
        return in_array($body[$this->field] ?? null, $this->states, true);
    }

    /** @param array<string, mixed> $body @return ?string يومٌ أو لحظة */
    public function endOf(array $body): ?string
    {
        foreach ($this->ends as $field) if (($body[$field] ?? null) !== null) return (string) $body[$field];

        return null;
    }
}
