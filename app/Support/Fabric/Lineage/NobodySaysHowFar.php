<?php

namespace App\Support\Fabric\Lineage;

use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;

/** حيث لا قارئَ يقول إلى أين وصل: لا يُدّعى أنّ الأيّام كاملة، ولا أنها ناقصة */
final class NobodySaysHowFar implements TellsHowFarASourceGoes
{
    public function of(string $company, array $sources, string $dataset): array
    {
        $told = [];
        foreach ($sources as $source) $told[$source] = new Covered($source, $dataset, Covered::UNTOLD);

        return $told;
    }
}
