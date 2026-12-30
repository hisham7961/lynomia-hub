<?php

namespace App\Support\Connect\Hooks;

use App\Support\Connect\Manifest\Messages;
use App\Support\Connect\Manifest\Place;
use App\Support\Connect\Reading\Exact;
use JsonException;

/**
 * ما تقوله رسالة: كلماتُها في مواضعها من المتن أو في رؤوسها. ولا يُصدَّق منها إلا بعد أن يصحّ توقيعُها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Hooks/Told.php
 */
final readonly class Told
{
    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function __construct(private array $body, private array $headers) {}

    /** @param  array<string, string>  $headers  باسمها بحروفٍ صغيرة */
    public static function read(string $body, array $headers = []): ?self
    {
        try {
            $told = Exact::json($body);
        } catch (JsonException) {
            return null;
        }

        return is_array($told) ? new self($told, $headers) : null;
    }

    /** كلمةٌ بسيطةٌ في رأسٍ أو موضع، أو null */
    public function word(string $at): ?string
    {
        $word = Messages::isAHeader($at) ? ($this->headers[strtolower($at)] ?? null) : $this->at($at);

        return is_string($word) || is_int($word) ? (trim((string) $word) === '' ? null : trim((string) $word)) : null;
    }

    private function at(string $place): mixed
    {
        return $place === '' ? $this->body : Place::read($place)->in($this->body, [], $this->body)[1];
    }
}
