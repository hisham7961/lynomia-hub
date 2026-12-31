<?php

namespace App\Support\Connect\Contracts;

use App\Support\Fabric\Contracts\Covered;

/**
 * إلى أين يبلغ ما جاءت به ملفّات. يجيب عنه من يُدخل الملفّات ويربطه بهذا الاسم؛ وحتى يفعل لا أحدَ يقول.
 */
interface TellsWhatWasBrought
{
    /**
     * @param  list<string>  $sources  كلُّها لهذه الشركة، من حساباتٍ تأتي بملفّات
     * @return array<string, Covered>  بمعرّف المصدر
     */
    public function of(string $company, array $sources, string $dataset): array;
}
