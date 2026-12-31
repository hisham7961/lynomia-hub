<?php

namespace App\Support\Fabric\Identity;

use App\Models\User;

/**
 * من قرّر، ولماذا، والحالُ التي قرأها: قرارٌ على ما تغيّر بعد قراءته يُردّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Decision.php
 */
final class Decision
{
    public readonly string $why;

    /** @param  int  $lock  `lock_version` كما عُرض */
    public function __construct(public readonly User $by, string $why, public readonly int $lock)
    {
        $this->why = mb_substr(trim($why), 0, 500);
        if ($this->why === '') throw new DecisionRefused('without_a_reason');
    }
}
