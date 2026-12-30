<?php

namespace App\Support\Connect\Contracts;

/**
 * جوابٌ حُكم عليه وهو ما يقول إنّه هو. وكلُّ ما عداه `Refused`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/Reply.php
 */
final readonly class Reply
{
    /**
     * @param  array<string, string>  $headers  بأحرفٍ صغيرة، وما يقرؤه البيانُ وحده
     * @param  array<array-key, mixed>|string  $body  ما في الجواب، أو نصُّ ملفّ
     */
    public function __construct(public int $status, public array $headers, public array|string $body, public int $bytes, public int $ms) {}
}
