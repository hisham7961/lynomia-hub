<?php

namespace App\Support\Connect\Way\Signers;

use App\Support\Connect\Contracts\Call;
use App\Support\Connect\Contracts\SignsARequest;
use App\Support\Connect\Way\Written;

/**
 * بصمةٌ بمفتاحٍ على ما يُسأل. تحت `with` يقول البيانُ ما يُوقَّع (`over`: نصٌّ فيه {method} {path} {query} {body}
 * {moment})، وبأيِّ سرّ (`key`)، وكيف يُكتب (`as`)، وأين يذهب (`to`، و`moment_to` للحظة). والاسمُ الذي يبدأ بـ`?` يذهب
 * في الاستعلام.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Signers/Hmac.php
 */
final class Hmac implements SignsARequest
{
    /** ما يجوز أن يُوقَّع من السؤال نفسِه. */
    public const OVER = ['method', 'path', 'query', 'body', 'moment'];

    public function headers(Call $call, array $secrets, array $settings): array
    {
        $moment = ($settings['moment'] ?? 'unix') === 'ms' ? (string) now()->getTimestampMs() : (string) now()->getTimestamp();
        $over = strtr((string) ($settings['over'] ?? '{body}'), [
            '{method}' => strtoupper($call->method), '{path}' => $call->path, '{query}' => Written::query($call->query),
            '{body}' => Written::body($call->body, $call->bodyAs), '{moment}' => $moment,
        ]);
        $raw = hash_hmac('sha256', $over, $secrets[$settings['key'] ?? 'secret'] ?? '', true);

        return array_filter([
            (string) ($settings['to'] ?? 'X-Signature') => ($settings['as'] ?? 'hex') === 'base64' ? base64_encode($raw) : bin2hex($raw),
            (string) ($settings['moment_to'] ?? '') => isset($settings['moment_to']) ? $moment : null,
        ], static fn (?string $one): bool => $one !== null);
    }
}
