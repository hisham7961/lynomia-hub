<?php

namespace App\Support\Connect\Files;

use RuntimeException;

/**
 * لم يُفعل ما طُلب من استيراد، وأسبابُه رموزٌ من مجموعة `problems` في `file_words.php`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/ImportRefused.php
 */
final class ImportRefused extends RuntimeException
{
    /** @var list<string> */
    public readonly array $problems;

    public function __construct(string ...$problems)
    {
        $this->problems = array_values($problems);
        parent::__construct(implode(', ', $problems));
    }
}
