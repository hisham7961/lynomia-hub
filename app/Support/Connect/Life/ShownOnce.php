<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectHook;
use SensitiveParameter;

/**
 * عنوانُ رسائلَ كما أُنشئ أو تغيّر الآن، ومعه ما يُقال هذه المرّةَ وحدها لمن فعل ذلك.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/ShownOnce.php
 */
final readonly class ShownOnce
{
    public function __construct(public ConnectHook $hook, #[SensitiveParameter] public ?string $address, #[SensitiveParameter] public ?string $secret) {}
}
