<?php

namespace App\Support\Fabric\Reconcile;

/** ما فعلته مطابقةٌ بالحالات. و`isWhole` باطلٌ حيث انتهى وقتُها قبل آخر الأيّام */
final class Looked
{
    /** @param list<string> $days أيّامٌ انتقل إليها ما كانت له حالةٌ هنا */
    public function __construct(public int $opened = 0, public int $reopened = 0, public int $explained = 0, public int $moved = 0, public int $settled = 0, public bool $isWhole = true, public array $days = []) {}

    public function and(self $other): void
    {
        $this->opened += $other->opened;
        $this->reopened += $other->reopened;
        $this->explained += $other->explained;
        $this->moved += $other->moved;
        $this->settled += $other->settled;
        $this->isWhole = $this->isWhole && $other->isWhole;
        $this->days = array_values(array_unique([...$this->days, ...$other->days]));
    }

    /** ما يعدّه كلُّ أثرٍ يُكتب في الخطوات */
    public function count(string $what): void
    {
        match ($what) {
            'opened' => $this->opened++,
            'reopened' => $this->reopened++,
            'explained' => $this->explained++,
            'settled' => $this->settled++,
            default => $this->moved++,
        };
    }
}
