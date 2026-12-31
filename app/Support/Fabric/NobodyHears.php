<?php

namespace App\Support\Fabric;

use App\Support\Fabric\Contracts\Contradiction;
use App\Support\Fabric\Contracts\NotesAConflict;
use App\Support\Fabric\Contracts\TellsWhatHappened;

/**
 * يقف حيث لا مستمعَ للحقائق: تدخل كما هي، ولا يُدّعى أنّ أحداً أُخبر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Missing/NobodyHears.php
 */
final class NobodyHears implements NotesAConflict, TellsWhatHappened
{
    public function tell(array $changes): void {}

    public function note(Contradiction $contradiction): void {}
}
