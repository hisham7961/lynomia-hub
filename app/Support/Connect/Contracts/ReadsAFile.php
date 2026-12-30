<?php

namespace App\Support\Connect\Contracts;

/**
 * صيغةُ كشفٍ ليست جدولاً عاديّاً. تقرأ ولا تتبع رابطاً ولا تشغّل شيئاً ولا تعرف عنواناً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/ReadsAFile.php
 */
interface ReadsAFile
{
    /** @return iterable<int, array<string, mixed>> صفوفٌ بأسماء الصيغة، بالسطر أو الموضع */
    public function rows(string $path): iterable;
}
