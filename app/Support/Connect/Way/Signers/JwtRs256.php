<?php

namespace App\Support\Connect\Way\Signers;

use App\Support\Connect\Contracts\Call;
use App\Support\Connect\Contracts\SignsARequest;

/**
 * دعوى تُصنع لكلِّ سؤالٍ من جديد. يقول البيانُ تحت `with` ما فيها، وتحت `key` أيُّ سرٍّ يوقّعها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Signers/JwtRs256.php
 */
final class JwtRs256 implements SignsARequest
{
    public function headers(Call $call, array $secrets, array $settings): array
    {
        $with = array_intersect_key($settings, array_flip(['iss', 'sub', 'aud', 'scope', 'lasts']));

        return ['Authorization' => 'Bearer '.Jwt::make('RS256', $with, $secrets[$settings['key'] ?? 'private_key'] ?? '', isset($settings['kid']) ? ['kid' => $settings['kid']] : [])];
    }
}
