<?php

namespace App\Support\Fabric\Contracts;

/**
 * يكتب أنّ مصدراً ناقض نفسَه، في معاملة الصفّ الذي رُئي فيه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/NotesAConflict.php
 */
interface NotesAConflict
{
    public function note(Contradiction $contradiction): void;
}
