<?php

namespace App\Support\Fabric\Intake;

use PDOException;

/**
 * معاملةٌ أكبر قرأت قبل أن تأخذ الدور، ودخلت صفحةٌ بين قراءتها ودورها: ما تراه أقدمُ ممّا قام. لا تُكتب الصفحةُ عليه.
 *
 * رمزُها ونصُّها ما تعيده القاعدةُ نفسُها لهذه الحال، فمن لفّها بـ`DB::transaction(…, 3)` تُعاد له من أوّلها.
 */
final class Overtaken extends PDOException
{
    public function __construct()
    {
        parent::__construct('Record has changed since last read in table \'fabric_turns\'');
        $this->code = '40001';
    }
}
