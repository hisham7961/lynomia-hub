<?php

namespace App\Support\Connect\Build;

use App\Support\Connect\Manifest\ShippedManifests;

/**
 * ما يلزم أن يجيب به نظامٌ تملكه الشركةُ ليُقرأ هنا، بحسب نوعه. كلُّ واحدٍ بيانٌ يأتي مع Hub، ويبدأ به موصلٌ يُكتب هنا نسخةً منه.
 * ووجودُ العقد لا يقول إنّ نظاماً يفي به: يُعرف ذلك حين يجيب واحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Build/OwnContracts.php
 */
final readonly class OwnContracts
{
    public const KEYS = ['own_shop', 'own_logistics', 'own_warehouse', 'supplier_portal', 'own_platform', 'own_marketing'];

    public function __construct(private ShippedManifests $shipped) {}

    /** @return array<string, array<string, mixed>> by key */
    public function all(): array
    {
        $all = [];

        foreach (self::KEYS as $key) {
            $told = $this->shipped->find($key, null, '');
            $told === null || $all[$key] = $told;
        }

        return $all;
    }

    /** @return array<string, mixed>|null */
    public function find(string $key): ?array
    {
        return in_array($key, self::KEYS, true) ? $this->shipped->find($key, null, '') : null;
    }
}
