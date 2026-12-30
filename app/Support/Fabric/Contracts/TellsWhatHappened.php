<?php

namespace App\Support\Fabric\Contracts;

/**
 * يسمع ما تغيّر من الحقائق **في المعاملة نفسها**: الخبرُ يقوم متى قامت حقيقتُه، ويسقط معها.
 *
 * مرّةً لكلِّ تغيير، ولا شيءَ عن صفٍّ قال ما قيل قبله. ومن يرمي هنا يُبطل الصفحةَ كلَّها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/TellsWhatHappened.php
 */
interface TellsWhatHappened
{
    /** @param list<FactChange> $changes من نوعٍ واحدٍ ومصدرٍ واحد، بترتيب مجيئها */
    public function tell(array $changes): void;
}
