<?php

namespace App\Support\Connect\Adapters\Shapes;

/**
 * إلى أين يقود إعلان، بقدر ما يُحفظ: صفحةُ المتجر بلا ما يتبع مسارَها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/Landing.php
 */
final class Landing
{
    /** ما بعد علامة السؤال يسمّي حملاتٍ وزوّاراً وقسائم. ولا يؤخذ منه شيء. */
    public static function path(mixed $address): ?string
    {
        $told = is_string($address) ? parse_url(trim($address)) : false;

        return is_array($told) && in_array(strtolower($told['scheme'] ?? ''), ['http', 'https'], true) && isset($told['host']) ? mb_substr($told['path'] ?? '/', 0, 500) : null;
    }
}
