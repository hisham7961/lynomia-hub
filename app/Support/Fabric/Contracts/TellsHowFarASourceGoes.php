<?php

namespace App\Support\Fabric\Contracts;

/**
 * ما تسأله صفحةٌ أو رقمٌ أو تنبيهٌ قبل أن يقول شيئاً عن أيّام: إلى أين قُرئ المصدرُ كاملاً، وكم تأخّر، وما ينقص.
 * يجيب عنه من يقرأ المصادر. ومن يسأل سأل عن حقّ القارئ في الشركة أوّلاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/TellsHowFarASourceGoes.php
 */
interface TellsHowFarASourceGoes
{
    /**
     * @param  list<string>  $sources  كلُّها لشركةٍ واحدة
     * @return array<string, Covered>  بمعرّف المصدر، لكلِّ ما سُئل عنه
     */
    public function of(string $company, array $sources, string $dataset): array;
}
