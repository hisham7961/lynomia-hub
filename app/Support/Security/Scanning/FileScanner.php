<?php

namespace App\Support\Security\Scanning;

/** الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Attachments/Scanning/FileScanner.php */
interface FileScanner
{
    /** كلمتُه في ملفٍّ على القرص. ومن لا جوابَ عنده يعيد «لم يُجب» ولا يرمي شيئاً */
    public function scan(string $path): ScanVerdict;

    /** @return array{engine: string, version: string}|null لا شيءَ حين لا يُجيب */
    public function about(): ?array;

    /** أيقول متى لم ينظر في الملف كلِّه، أم يقول عنه «سليم»؟ */
    public function tellsWhatItLeft(): bool;
}
