<?php

namespace App\Support\Fabric\Contracts;

/**
 * ما صار إليه الإدخال. كلُّ ما رُدّ مذكورٌ هنا بسببه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/Taken.php
 */
final class Taken
{
    /**
     * @param  list<array{key: ?string, why: string, field: ?string}>  $refused  `why` رمزٌ ثابت
     * @param  array<array-key, int>  $states  المفتاحُ ⇐ رقمُ حالته التي قالها الصفّ. للملفّ وحده: يُسترجَع
     */
    public function __construct(
        public readonly int $seen,
        public readonly int $fresh = 0,
        public readonly int $changed = 0,
        public readonly int $same = 0,
        public readonly int $older = 0,
        public readonly int $gone = 0,
        public readonly array $refused = [],
        public readonly array $states = [],
    ) {}

    public function and(self $more): self
    {
        return new self(
            $this->seen + $more->seen, $this->fresh + $more->fresh, $this->changed + $more->changed, $this->same + $more->same,
            $this->older + $more->older, $this->gone + $more->gone, [...$this->refused, ...$more->refused],
            $more->states === [] ? $this->states : array_replace($this->states, $more->states),
        );
    }
}
